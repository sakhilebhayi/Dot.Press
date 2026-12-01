<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Attribute types after the casts below, for static analysis.
 *
 * @property array<mixed>|null $state
 * @property array<mixed>|null $command
 * @property Carbon|null $last_seen
 * @property Carbon|null $ended_at
 */
class PresentSession extends Model
{
    protected $fillable = ['deck_id', 'user_id', 'token', 'slide_index', 'step', 'state', 'command', 'last_seen', 'ended_at'];

    protected function casts(): array
    {
        return ['state' => 'array', 'command' => 'array', 'last_seen' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<Deck, $this> */
    public function deck(): BelongsTo
    {
        return $this->belongsTo(Deck::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
