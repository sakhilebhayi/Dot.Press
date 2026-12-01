<?php

namespace App\Notifications\Channels;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;

/**
 * The `database` notification channel, bound in place of Laravel's (AppServiceProvider). Notifications that implement
 * CoalescesInDatabase update a recent matching row instead of adding a duplicate (R3-08: sixteen identical mention rows
 * from one burst of comments); every other notification is stored exactly as before. It runs in the queue worker, which
 * is serialised, so two deliveries of the same burst cannot both miss the row.
 */
class CoalescingDatabaseChannel extends DatabaseChannel
{
    /**
     * @param  mixed  $notifiable
     * @return Model
     */
    public function send($notifiable, Notification $notification)
    {
        if (! $notification instanceof CoalescesInDatabase) {
            return parent::send($notifiable, $notification);
        }

        $payload = $this->buildPayload($notifiable, $notification);
        $query = $notifiable->routeNotificationFor('database', $notification)
            ->where('type', $payload['type'])
            ->where('created_at', '>=', now()->subSeconds($notification->coalesceWindowSeconds()));
        foreach ($notification->coalesceKey($notifiable) as $path => $value) {
            $query->where('data->'.$path, $value);
        }

        $existing = $query->latest()->first();
        if (! $existing instanceof DatabaseNotification) {
            return parent::send($notifiable, $notification);
        }

        $existing->forceFill([
            'data' => $notification->coalesce((array) $existing->data, $payload['data']),
            'read_at' => null,
            'created_at' => now(),
        ])->save();

        return $existing;
    }
}
