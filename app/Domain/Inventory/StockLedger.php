<?php

namespace App\Domain\Inventory;

use App\Domain\Sync\PushScheduler;
use Illuminate\Support\Facades\DB;

/**
 * The only code that changes stock. Every change is one guarded UPDATE (no read-then-write race), one ledger row,
 * a version bump, and every channel listing of the SKU marked as owing a push. Pushes are dispatched after commit;
 * if that dispatch is lost, the reconciler finds the listing by dirty_version > pushed_version.
 */
final class StockLedger
{
    public function __construct(private readonly PushScheduler $pushes) {}

    /** Reserve up to $quantity. Returns how many were reserved: less than asked when stock ran out, never negative. */
    public function reserve(int $variantId, int $quantity, string $reference): int
    {
        return $this->change($variantId, 'reserve', $reference, function () use ($variantId, $quantity) {
            $row = DB::selectOne('select on_hand - reserved as free from stock_levels where variant_id = ? for update', [$variantId]);
            $take = min($quantity, max(0, (int) ($row->free ?? 0)));
            if ($take > 0) {
                DB::update('update stock_levels set reserved = reserved + ? where variant_id = ? and reserved + ? <= on_hand', [$take, $variantId, $take]);
            }

            return [0, $take];
        });
    }

    public function release(int $variantId, int $quantity, string $reference): void
    {
        $this->change($variantId, 'release', $reference, function () use ($variantId, $quantity) {
            $released = DB::update('update stock_levels set reserved = reserved - ? where variant_id = ? and reserved >= ?', [$quantity, $variantId, $quantity]);
            if ($released === 0) {
                throw new \DomainException("cannot release {$quantity} of variant {$variantId}: not that many reserved");
            }

            return [0, -$quantity];
        });
    }

    /** A reserved unit leaves the warehouse. */
    public function ship(int $variantId, int $quantity, string $reference): void
    {
        $this->change($variantId, 'ship', $reference, function () use ($variantId, $quantity) {
            $shipped = DB::update('update stock_levels set on_hand = on_hand - ?, reserved = reserved - ? where variant_id = ? and reserved >= ?',
                [$quantity, $quantity, $variantId, $quantity]);
            if ($shipped === 0) {
                throw new \DomainException("cannot ship {$quantity} of variant {$variantId}: not that many reserved");
            }

            return [-$quantity, -$quantity];
        });
    }

    /** Stock count, goods received, or a channel adjustment applied to the ledger. */
    public function setOnHand(int $variantId, int $onHand, string $reference, string $reason = 'adjust'): void
    {
        $this->change($variantId, $reason, $reference, function () use ($variantId, $onHand) {
            $row = DB::selectOne('select on_hand, reserved from stock_levels where variant_id = ? for update', [$variantId]);
            if ($row === null) {
                DB::insert('insert into stock_levels (variant_id, on_hand, reserved, version) values (?, ?, 0, 0)', [$variantId, $onHand]);

                return [$onHand, 0];
            }
            if ($onHand < $row->reserved) {
                throw new \DomainException("on hand {$onHand} is below the {$row->reserved} units already reserved");
            }
            DB::update('update stock_levels set on_hand = ? where variant_id = ?', [$onHand, $variantId]);

            return [$onHand - $row->on_hand, 0];
        });
    }

    /**
     * @param  callable(): array{int, int}  $apply  returns [delta on hand, delta reserved]
     */
    private function change(int $variantId, string $reason, string $reference, callable $apply): mixed
    {
        $result = DB::transaction(function () use ($variantId, $reason, $reference, $apply) {
            [$dOnHand, $dReserved] = $apply();
            if ($dOnHand === 0 && $dReserved === 0) {
                return 0;
            }
            DB::update('update stock_levels set version = version + 1, updated_at = now() where variant_id = ?', [$variantId]);
            $version = (int) DB::scalar('select version from stock_levels where variant_id = ?', [$variantId]);
            DB::table('stock_moves')->insert(['variant_id' => $variantId, 'delta_on_hand' => $dOnHand, 'delta_reserved' => $dReserved,
                'reason' => $reason, 'reference' => $reference]);
            DB::update('update channel_listings set dirty_version = ? where variant_id = ? and dirty_version < ?', [$version, $variantId, $version]);
            DB::afterCommit(fn () => $this->pushes->forVariant($variantId));

            return $reason === 'reserve' ? $dReserved : $dOnHand;
        }, attempts: 3);

        return $result;
    }
}
