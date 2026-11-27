<?php

namespace App\Models;

use App\Services\WasabiService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Facades\Log;
use Throwable;

class IncidentReport extends Model
{
    use HasFactory;

    protected $fillable = [
        'public_user_id',
        'application_id',
        'organization_id',
        'assigned_to_user_id',
        'meter_id',
        'country_id',
        'city_id',
        'commune_id',
        'address',
        'latitude',
        'longitude',
        'location_accuracy',
        'location_source',
        'network_type',
        'signal_code',
        'signal_label',
        'signal_sub_type_id',
        'signal_sub_type_code',
        'signal_sub_type_label',
        'incident_type',
        'reference',
        'description',
        'signal_payload',
        'signal_attachment',
        'target_sla_hours',
        'occurred_at',
        'status',
        'payment_status',
        'paid_at',
        'taken_in_charge_at',
        'resolved_at',
        'official_response',
        'resolution_confirmation_status',
        'resolution_confirmed_at',
        'resolution_confirmed_without_ai_validation',
        'damage_summary',
        'damage_amount_estimated',
        'damage_notes',
        'damage_attachment',
        'purchase_receipt_id',
        'damage_declared_at',
        'damage_resolution_status',
        'damage_resolution_notes',
        'damage_resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'paid_at' => 'datetime',
            'taken_in_charge_at' => 'datetime',
            'resolved_at' => 'datetime',
            'resolution_confirmed_at' => 'datetime',
            'resolution_confirmed_without_ai_validation' => 'boolean',
            'damage_declared_at' => 'datetime',
            'damage_resolved_at' => 'datetime',
            'signal_payload' => 'array',
            'signal_attachment' => 'array',
            'damage_attachment' => 'array',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'location_accuracy' => 'integer',
            'damage_amount_estimated' => 'decimal:2',
        ];
    }

    public function publicUser(): BelongsTo
    {
        return $this->belongsTo(PublicUser::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function meter(): BelongsTo
    {
        return $this->belongsTo(Meter::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function commune(): BelongsTo
    {
        return $this->belongsTo(Commune::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function callCenterContacts(): MorphMany
    {
        return $this->morphMany(CallCenterContact::class, 'contactable');
    }

    public function latestCallCenterContact(): MorphOne
    {
        return $this->morphOne(CallCenterContact::class, 'contactable')->latestOfMany('called_at');
    }

    public function signalSubType(): BelongsTo
    {
        return $this->belongsTo(SignalSubType::class);
    }

    public function reparationCase(): HasOne
    {
        return $this->hasOne(ReparationCase::class);
    }

    public function purchaseReceipt(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceipt::class);
    }

    public function notificationContexts(): HasMany
    {
        return $this->hasMany(IncidentReportNotificationContext::class);
    }

    public function scopeAvailableForProcessing(Builder $query): Builder
    {
        return $query->whereIn('payment_status', ['paid', 'not_required']);
    }

    public function resolvedDamageAttachment(): mixed
    {
        return $this->resolveStoredFilePayload($this->damage_attachment);
    }

    public function resolvedSignalAttachment(): mixed
    {
        return $this->resolveStoredFilePayload($this->signal_attachment);
    }

    public function resolvedSignalPayload(): array
    {
        if (! is_array($this->signal_payload)) {
            return [];
        }

        return collect($this->signal_payload)
            ->map(fn (mixed $value): mixed => $this->resolveStoredFilePayload($value))
            ->all();
    }

    private function resolveStoredFilePayload(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $resolvedValue = $value;

        if (filled($value['temporary_url'] ?? null) || filled($value['data_url'] ?? null)) {
            $resolvedValue['temporary_url'] = $value['temporary_url'] ?? $value['data_url'];

            return $resolvedValue;
        }

        if (blank($value['path'] ?? null)) {
            $resolvedValue['temporary_url'] = null;

            return $resolvedValue;
        }

        try {
            $resolvedValue['temporary_url'] = app(WasabiService::class)->temporaryUrl($value['path']);
        } catch (Throwable $exception) {
            Log::warning('Impossible de generer le lien temporaire d une piece jointe de signalement.', [
                'incident_report_id' => $this->id,
                'path' => $value['path'] ?? null,
                'message' => $exception->getMessage(),
            ]);

            $resolvedValue['temporary_url'] = null;
            $resolvedValue['unavailable'] = true;
        }

        return $resolvedValue;
    }
}
