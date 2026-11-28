<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Throwable;

class EmailLog extends Model
{
    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'event',
        'event_label',
        'status',
        'recipient_user_id',
        'recipient_name',
        'recipient_email',
        'subject',
        'body_text',
        'mailer',
        'from_address',
        'booking_reference',
        'error_message',
        'meta',
        'sent_at',
    ];

    protected $casts = [
        'meta' => 'array',
        'sent_at' => 'datetime',
    ];

    /**
     * Safely persist an outbound email audit record without interrupting primary workflows.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function record(array $attributes): ?self
    {
        try {
            if (! Schema::hasTable('email_logs')) {
                return null;
            }

            if (! isset($attributes['sent_at'])) {
                $attributes['sent_at'] = now();
            }

            return static::create($attributes);
        } catch (Throwable) {
            return null;
        }
    }
}
