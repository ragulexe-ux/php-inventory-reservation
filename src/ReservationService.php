<?php
declare(strict_types=1);

final class OutOfStock extends RuntimeException {}
final class RequestConflict extends RuntimeException {}

final class ReservationService
{
    public function __construct(private readonly PDO $db)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        }
    }

    /**
     * Reserve units of one SKU. A successful request key may be replayed
     * with the same parameters, but never applied to stock twice.
     *
     * @return array{request_key:string, sku:string, quantity:int}
     */
    public function reserve(string $key, string $sku, int $quantity): array
    {
        if (!preg_match('/\A[a-zA-Z0-9_-]{16,64}\z/', $key)
            || !preg_match('/\A[A-Z0-9-]{1,32}\z/', $sku)
            || $quantity < 1 || $quantity > 10000) {
            throw new InvalidArgumentException('Invalid request.');
        }
        $this->db->beginTransaction();
        try {
            // Claim the idempotency key before touching inventory. Concurrent
            // copies contend on the primary key, not an application-side check.
            $claim = $this->db->prepare(
                'INSERT INTO reservations (request_key, sku, quantity)
                 VALUES (:request_key, :sku, :quantity)'
            );
            $claim->execute(['request_key' => $key, 'sku' => $sku, 'quantity' => $quantity]);

            // Atomic conditional update prevents overselling under contention.
            $update = $this->db->prepare(
                'UPDATE inventory SET available = available - :decrement
                 WHERE sku = :sku AND available >= :minimum'
            );
            $update->execute(['decrement' => $quantity, 'sku' => $sku, 'minimum' => $quantity]);
            if ($update->rowCount() !== 1) {
                throw new OutOfStock('Insufficient stock or unknown SKU.');
            }
            // Record the event in the same transaction. A future dispatcher
            // can publish it without holding inventory locks over network I/O.
            $event = $this->db->prepare(
                'INSERT INTO inventory_outbox (request_key, event_type, sku, quantity)
                 VALUES (:request_key, :event_type, :sku, :quantity)'
            );
            $event->execute([
                'request_key' => $key,
                'event_type' => 'stock.reserved',
                'sku' => $sku,
                'quantity' => $quantity,
            ]);
            $this->db->commit();
            return ['request_key' => $key, 'sku' => $sku, 'quantity' => $quantity];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            // SQLSTATE 23000 includes other constraint failures: verify an
            // actual committed row with this exact key before treating as replay.
            if ($error instanceof PDOException && $error->getCode() === '23000') {
                $read = $this->db->prepare(
                    'SELECT sku, quantity FROM reservations WHERE request_key = :request_key'
                );
                $read->execute(['request_key' => $key]);
                $previous = $read->fetch(PDO::FETCH_ASSOC);
                if ($previous !== false) {
                    if ($previous['sku'] !== $sku || (int)$previous['quantity'] !== $quantity) {
                        throw new RequestConflict('Request key reused with different parameters.', 0, $error);
                    }
                    return ['request_key' => $key, 'sku' => $sku, 'quantity' => $quantity];
                }
            }
            throw $error;
        }
    }
}
