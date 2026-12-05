<?php
declare(strict_types=1);

namespace App\Domain\Groups;

use App\Core\Db;
use App\Core\FeatureGate;
use App\Core\HttpException;
use App\Core\Settings;
use App\Domain\Wallet\Ledger;

/**
 * Paid membership of a premium group.
 *
 * The price of a group is expressed in whole coins (1 coin =
 * `wallet.coin_subunits` ledger units). The purchase is a double entry
 * ledger sale: the buyer's wallet is debited, the group owner is credited
 * with the creator share and the platform keeps its commission.
 *
 * Everything happens inside ONE transaction: when the buyer does not have
 * enough coins not a single row is written.
 */
final class PremiumAccess
{
    /** Ledger sale type used for group memberships. */
    public const SALE_TYPE = 'premium_group';

    /** `premium_items.item_type` used for group memberships. */
    public const ITEM_TYPE = 'group';

    /** Feature flag that switches paid group memberships on and off. */
    public const FEATURE = 'groups.premium_join';

    /**
     * The price of a group in ledger units.
     */
    public static function priceUnits(int $groupId): int
    {
        $units = Db::val('SELECT `join_price_units` FROM `groups` WHERE `id` = ? LIMIT 1', [$groupId], 0);
        return (int) $units;
    }

    /**
     * The price of a group in whole coins.
     */
    public static function priceCoins(int $groupId): int
    {
        $subunits = max(1, Settings::settingInt('wallet.coin_subunits', null, 100));
        return intdiv(self::priceUnits($groupId) + intdiv($subunits, 2), $subunits);
    }

    /**
     * Join a group, paying the owner when the group is premium.
     *
     * @return array<string,mixed>
     */
    public static function join(int $groupId, int $userId): array
    {
        $group = GroupService::require($groupId);
        $membership = MemberService::row($groupId, $userId);

        if ($membership !== null && (string) $membership['status'] === MemberService::STATUS_ACTIVE) {
            throw HttpException::conflict('You are already a member of this group.');
        }
        if ($membership !== null && (string) $membership['status'] === MemberService::STATUS_BANNED) {
            throw HttpException::forbidden('You are banned from this group.');
        }
        if ((string) $group['privacy'] !== GroupService::PRIVACY_PUBLIC) {
            throw HttpException::forbidden('This group is private. Ask an admin for an invitation.');
        }

        $priceUnits = (int) ($group['join_price_units'] ?? 0);
        $ownerId = (int) $group['owner_id'];

        if ($priceUnits > 0) {
            FeatureGate::assert(self::FEATURE, $userId);
            if ($ownerId === $userId) {
                throw HttpException::conflict('You already own this group.');
            }
            return self::purchase($group, $userId, $priceUnits);
        }

        return self::attach($groupId, $userId, $membership, 0);
    }

    /**
     * Buy the membership. Atomic: nothing is written when it fails.
     *
     * @param array<string,mixed> $group
     * @return array<string,mixed>
     */
    private static function purchase(array $group, int $buyerId, int $priceUnits): array
    {
        $groupId = (int) $group['id'];
        $ownerId = (int) $group['owner_id'];

        // The balance is checked inside the transaction so a concurrent
        // purchase cannot push the buyer below zero.
        return Db::transaction(static function () use ($group, $groupId, $ownerId, $buyerId, $priceUnits): array {
            \App\Domain\Wallet\WalletService::assertSpendable($buyerId);

            $balance = Ledger::balance($buyerId);
            if ($balance < $priceUnits) {
                throw HttpException::badRequest('You do not have enough coins to join this group.', [
                    'balance_units' => $balance,
                    'required_units' => $priceUnits,
                ]);
            }

            $sale = Ledger::splitSale(
                $buyerId,
                $ownerId,
                $priceUnits,
                self::SALE_TYPE,
                $groupId,
                'Premium group membership: ' . (string) $group['name']
            );

            Db::insert('premium_purchases', [
                'user_id' => $buyerId,
                'item_type' => self::ITEM_TYPE,
                'ref_id' => $groupId,
                'units' => $priceUnits,
                'created_at' => Db::now(),
            ]);

            // The premium catalogue keeps the same price and the buyer gets
            // the matching unlock, so the premium module shows the very same
            // access as the group membership.
            $premiumItemId = self::syncPremiumItem($group, $priceUnits);
            if ($premiumItemId !== null) {
                self::writeUnlock($buyerId, $premiumItemId, $priceUnits);
            }

            $membership = self::attach($groupId, $buyerId, MemberService::row($groupId, $buyerId), $priceUnits);

            return [
                'membership' => $membership,
                'sale' => $sale,
                'price_units' => $priceUnits,
            ];
        });
    }

    /**
     * Create / refresh the `group_members` row and join the conversation.
     *
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>
     */
    private static function attach(int $groupId, int $userId, ?array $existing, int $priceUnits): array
    {
        $now = Db::now();
        $data = [
            'group_id' => $groupId,
            'user_id' => $userId,
            'role' => MemberService::ROLE_MEMBER,
            'status' => MemberService::STATUS_ACTIVE,
            'premium_paid' => $priceUnits > 0 ? 1 : 0,
            'joined_at' => $now,
            'left_at' => null,
            'updated_at' => $now,
        ];
        if ($existing === null) {
            $data['created_at'] = $now;
            Db::insert('group_members', $data);
        } else {
            Db::update('group_members', $data, '`id` = ?', [(int) $existing['id']]);
        }

        $conversationId = MemberService::conversationId($groupId);
        if ($conversationId !== null) {
            MemberService::joinConversation($conversationId, $userId, MemberService::ROLE_MEMBER, $now);
        }

        return MemberService::row($groupId, $userId) ?? [];
    }

    /**
     * Keep the premium catalogue in sync with the group price so the
     * premium module can show the same price.
     *
     * An item that an administrator already priced is never overwritten.
     *
     * @param array<string,mixed> $group
     * @return int|null the premium item id
     */
    private static function syncPremiumItem(array $group, int $priceUnits): ?int
    {
        $groupId = (int) $group['id'];
        $creatorId = (int) $group['owner_id'];
        $now = Db::now();

        $existing = Db::one(
            'SELECT `id` FROM `premium_items` WHERE `item_type` = ? AND `ref_id` = ? ORDER BY `id` DESC LIMIT 1',
            [self::ITEM_TYPE, $groupId]
        );
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $id = Db::insert('premium_items', [
            'creator_id' => $creatorId,
            'item_type' => self::ITEM_TYPE,
            'ref_id' => $groupId,
            'title' => (string) $group['name'],
            'price_units' => $priceUnits,
            'access_mode' => 'permanent',
            'duration_hours' => 0,
            'is_bundle' => 0,
            'currency' => Ledger::CURRENCY,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $id;
    }

    /**
     * Record the unlock that belongs to the purchase.
     */
    private static function writeUnlock(int $buyerId, int $premiumItemId, int $priceUnits): void
    {
        $exists = Db::exists('unlocks', '`user_id` = ? AND `premium_item_id` = ?', [$buyerId, $premiumItemId]);
        if ($exists) {
            return;
        }
        $now = Db::now();
        Db::insert('unlocks', [
            'user_id' => $buyerId,
            'premium_item_id' => $premiumItemId,
            'cost_units' => $priceUnits,
            'unlocked_at' => $now,
            'expires_at' => null,
            'created_at' => $now,
        ]);
    }
}
