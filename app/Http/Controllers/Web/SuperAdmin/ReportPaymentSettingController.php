<?php

namespace App\Http\Controllers\Web\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\ReportPaymentSetting;
use App\Support\Audit\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ReportPaymentSettingController extends Controller
{
    public function edit(): View
    {
        return view('super-admin.report-payment-settings.edit', [
            'setting' => ReportPaymentSetting::current(),
        ]);
    }

    public function update(Request $request, ActivityLogger $activityLogger): RedirectResponse
    {
        $setting = ReportPaymentSetting::current();
        $before = [
            'payment_required' => $setting->payment_required,
            'damage_payment_required' => $setting->damage_payment_required,
        ];
        $paymentRequired = $request->boolean('payment_required');
        $damagePaymentRequired = $request->boolean('damage_payment_required');

        $setting->update([
            'payment_required' => $paymentRequired,
            'damage_payment_required' => $damagePaymentRequired,
            'updated_by_user_id' => $request->user()?->id,
        ]);

        $activityLogger->log(
            'public_report.payment_requirement_updated',
            'Mise à jour des règles de paiement des signalements et des déclarations de dommages.',
            $setting,
            [
                'before' => $before,
                'after' => [
                    'payment_required' => $paymentRequired,
                    'damage_payment_required' => $damagePaymentRequired,
                ],
            ],
            $request,
            $request->user(),
        );

        return back()->with('success', 'Les règles de paiement ont été mises à jour.');
    }
}
