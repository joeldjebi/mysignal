<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportPaymentSetting extends Model
{
    protected $fillable = [
        'payment_required',
        'damage_payment_required',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'payment_required' => 'boolean',
            'damage_payment_required' => 'boolean',
        ];
    }

    public static function current(): self
    {
        return self::query()->first()
            ?? self::query()->create([
                'payment_required' => false,
                'damage_payment_required' => false,
            ]);
    }

    public static function isPaymentRequired(): bool
    {
        return self::current()->payment_required;
    }

    public static function isDamagePaymentRequired(): bool
    {
        return self::current()->damage_payment_required;
    }
}
