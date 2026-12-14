<?php

namespace App\Models;

use App\Support\IdFormat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PBI-21 / PBI-22 — Safety Talk sebagai kegiatan yang dicatat karyawan lalu diverifikasi HSE.
 *
 *   status = draft                    -> "Belum Diverifikasi"
 *   status = published / verified_at  -> "Terverifikasi"
 *   deleted_at terisi                 -> "Diarsipkan" (status asli dipertahankan agar bisa dipulihkan)
 */
class SafetyTalk extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_PENDING = 'draft';

    public const STATUS_VERIFIED = 'published';

    /** Aktivitas pada sap_entries / sap_point_rules untuk Safety Talk terverifikasi. */
    public const ACTIVITY_SAP = 'safety_talk_published';

    protected $table = 'safety_talk';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'held_at' => 'datetime',
            'published_at' => 'datetime',
            'verified_at' => 'datetime',
            'participants_count' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by')->withTrashed();
    }

    public function deleter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by')->withTrashed();
    }

    public function readers()
    {
        return $this->belongsToMany(User::class, 'safety_talk_reads')->withPivot('read_at');
    }

    public function code(): string
    {
        $year = ($this->held_at ?? $this->created_at ?? now())->copy()->timezone(IdFormat::TZ)->format('Y');

        return sprintf('ST-%s-%04d', $year, $this->id);
    }

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED || $this->verified_at !== null;
    }

    public function isPending(): bool
    {
        return ! $this->trashed() && ! $this->isVerified();
    }

    public function statusLabel(): string
    {
        if ($this->trashed()) {
            return 'Diarsipkan';
        }

        return $this->isVerified() ? 'Terverifikasi' : 'Belum Diverifikasi';
    }

    public function statusBadge(): string
    {
        if ($this->trashed()) {
            return 'gray';
        }

        return $this->isVerified() ? 'green' : 'amber';
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('status', self::STATUS_VERIFIED)->orWhereNotNull('verified_at'));
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', '!=', self::STATUS_VERIFIED)->whereNull('verified_at');
    }

    /** Admin melihat semua; karyawan hanya kegiatan yang ia catat sendiri. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->isAdmin() ? $query : $query->where('created_by', $user->id);
    }

    /** @param array<string, mixed> $filters */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['q'] ?? null, function (Builder $q, string $term) {
                $like = '%'.IdFormat::escapeLike($term).'%';

                $q->where(function (Builder $w) use ($like, $term) {
                    $w->where('topic', 'like', $like)
                        ->orWhereHas('creator', fn (Builder $c) => $c->where('name', 'like', $like));

                    if (preg_match('/^ST-(?:\d{4}-)?0*(\d+)$/i', trim($term), $m)) {
                        $w->orWhere('id', (int) $m[1]);
                    }
                });
            })
            ->when(($filters['status'] ?? null) === 'verified', fn (Builder $q) => $q->verified())
            ->when(($filters['status'] ?? null) === 'pending', fn (Builder $q) => $q->pending())
            ->when($filters['from'] ?? null, fn (Builder $q, string $v) => $q->where('held_at', '>=', IdFormat::startOfDayUtc($v)))
            ->when($filters['to'] ?? null, fn (Builder $q, string $v) => $q->where('held_at', '<=', IdFormat::endOfDayUtc($v)));
    }
}
