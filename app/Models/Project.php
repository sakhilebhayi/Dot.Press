<?php

namespace App\Models;

use App\Models\Scopes\ProjectAccessScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Project extends Model
{
    protected $fillable = [
        'user_id',
        'team_id',
        'name',
        'slug',
        'description',
        'settings',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('team', new ProjectAccessScope);
    }

    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    /** The project a team's work goes into when nobody named another one. */
    public const WORKSPACE = 'Dot.Press Workspace';

    /**
     * The team's workspace, made on first use. Whoever makes it holds the team's row while looking again, so two people
     * who start at the same moment share one. Do not call it inside a transaction that has already read something:
     * on MariaDB such a transaction would not see the workspace the other person just made.
     */
    public static function workspaceOf(int $teamId, User $user): self
    {
        return static::findWorkspace($teamId) ?? DB::transaction(function () use ($teamId, $user): self {
            Team::whereKey($teamId)->lockForUpdate()->value('id');

            return static::findWorkspace($teamId) ?? static::create([
                'team_id' => $teamId,
                'user_id' => $user->id,
                'name' => self::WORKSPACE,
                'slug' => 'dot-press-workspace',
                'settings' => ['theme' => 'default'],
            ]);
        });
    }

    /** @phpstan-impure someone else may make it between two looks */
    public static function findWorkspace(int $teamId): ?self
    {
        return static::query()->where('team_id', $teamId)->where('name', self::WORKSPACE)->orderBy('id')->first();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return HasMany<Deck, $this> */
    public function decks(): HasMany
    {
        return $this->hasMany(Deck::class);
    }

    /** @return HasMany<Asset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }
}
