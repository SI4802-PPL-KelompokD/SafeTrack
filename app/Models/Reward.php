<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Reward extends Model
{
    protected $table = 'rewards';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'required_points' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function monthlySummaries()
    {
        return $this->hasMany(SapMonthlySummary::class, 'eligible_reward_id');
    }

    public function aturanKonversi(): HasOne
    {
        return $this->hasOne(AturanKonversiPoin::class, 'reward_id');
    }

    public function redemptions()
    {
        return $this->hasMany(RewardRedemption::class, 'reward_id');
    }
}
