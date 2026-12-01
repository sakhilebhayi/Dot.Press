<?php

namespace App\Models;

use App\Models\Concerns\HasUserScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiUsageLog extends Model
{
    use HasUserScope;

    protected $fillable = [
        'user_id',
        'deck_id',
        'slide_id',
        'action',
        'provider',
        'model',
        'safety_blocked',
        'safety_reason',
        'status',
        'input_tokens',
        'output_tokens',
        'latency_ms',
        'prompt',
        'response',
        'error_message',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'safety_blocked' => 'boolean',
            'meta' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Deck, $this> */
    public function deck(): BelongsTo
    {
        return $this->belongsTo(Deck::class);
    }

    /** @return BelongsTo<Slide, $this> */
    public function slide(): BelongsTo
    {
        return $this->belongsTo(Slide::class);
    }
}
