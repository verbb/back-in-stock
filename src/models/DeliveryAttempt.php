<?php
namespace verbb\backinstock\models;

use craft\base\Model;

class DeliveryAttempt extends Model
{
    // Constants
    // =========================================================================

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_UNKNOWN = 'unknown';

    // Cancels that end a selected send before delivery because the subscription ended or the product went offline for
    // the subscriber's site. These give the place back to the restock. A listener's `send-cancelled` keeps its place,
    // because it doesn't end the subscription.
    public const PLACE_RELEASING_CANCELS = ['subscription-inactive', 'variant-unavailable'];
}
