<?php
namespace verbb\backinstock\helpers;

use verbb\backinstock\models\Settings;

class RecipientSelection
{
    // Static Methods
    // =========================================================================

    public static function selectionLimit(string $policy, bool $inventoryTracked, int $stock, int $subscribersPerUnit, int $eligibleCount, int $alreadySelected, int $usedPlaces = 0): int
    {
        $capacity = $eligibleCount + $alreadySelected;

        if ($policy === Settings::NOTIFICATION_POLICY_STOCK_MATCHED && $inventoryTracked) {
            $capacity = self::stockCapacity($stock, $subscribersPerUnit, $usedPlaces);
        }

        return max(0, min($eligibleCount + $alreadySelected, $capacity) - $alreadySelected);
    }

    /**
     * How many subscribers a restock can have selected in total. `$usedPlaces` are those selected for units that had gone
     * by the time more stock was added.
     */
    public static function stockCapacity(int $stock, int $subscribersPerUnit, int $usedPlaces = 0): int
    {
        return max(0, $stock * $subscribersPerUnit) + $usedPlaces;
    }
}
