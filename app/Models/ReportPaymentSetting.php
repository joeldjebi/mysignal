<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportPaymentSetting extends Model
{
    protected $fillable = [
        'payment_required',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'payment_required' => 'boolean',
        ];
    }

    public static function current(): self
    {
        return self::query()->first()
            ?? self::query()->create([
                'payment_required' => false,
            ]);
    }

    public static function isPaymentRequired(): bool
    {
        return self::current()->payment_required;
    }
}
