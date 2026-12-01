<?php

namespace App\Models;

use App\Models\Concerns\HasDeckAccessScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Attribute types after the casts below, for static analysis.
 *
 * @property array<mixed>|null $theme
 * @property array<mixed>|null $sections
 * @property bool $is_template
 * @property bool $share_allow_download
 * @property Carbon|null $share_expires_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $archived_at
 * @property int $w
 * @property int $h
 * @property int $rev
 */
class Deck extends Model
{
    use HasDeckAccessScope;

    public const STATUSES = ['draft', 'in_review', 'approved'];

    public const VISIBILITIES = ['private', 'team', 'link'];

    protected $fillable = [
        'project_id',
        'user_id',
        'title',
        'theme',
        'sort_order',
        'is_template',
        'w',
        'h',
        'status',
        'visibility',
        'rev',
        'sections',
        'archived_at',
        'template_category',
        'template_blurb',
    ];

    /** Never mass assigned: the sharing secrets and the approval stamp are only set by their own services. */
    protected $hidden = ['share_password', 'share_token', 'preview', 'content_hash'];

    protected function casts(): array
    {
        return [
            'theme' => 'array',
            'sections' => 'array',
            'is_template' => 'boolean',
            'share_allow_download' => 'boolean',
            'share_expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'archived_at' => 'datetime',
            'w' => 'integer',
            'h' => 'integer',
            'rev' => 'integer',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<Slide, $this> */
    public function slides(): HasMany
    {
        return $this->hasMany(Slide::class)->orderBy('sort_order');
    }

    /** @return HasMany<DeckChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(DeckChange::class);
    }

    /** @return HasMany<DeckVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(DeckVersion::class);
    }

    /** @return HasMany<DeckShare, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(DeckShare::class);
    }

    /** @return HasMany<DeckComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(DeckComment::class);
    }

    /** @return HasMany<DeckReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(DeckReview::class);
    }

    /** @return HasMany<DeckActivity, $this> */
    public function activity(): HasMany
    {
        return $this->hasMany(DeckActivity::class);
    }

    /** @return HasMany<DeckPresence, $this> */
    public function presence(): HasMany
    {
        return $this->hasMany(DeckPresence::class);
    }

    /** @return HasMany<DeckExport, $this> */
    public function exports(): HasMany
    {
        return $this->hasMany(DeckExport::class);
    }

    /** @return HasMany<PresentSession, $this> */
    public function presentSessions(): HasMany
    {
        return $this->hasMany(PresentSession::class);
    }
}
