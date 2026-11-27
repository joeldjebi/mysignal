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
        $before = $setting->payment_required;
        $paymentRequired = $request->boolean('payment_required');

        $setting->update([
            'payment_required' => $paymentRequired,
            'updated_by_user_id' => $request->user()?->id,
        ]);

        $activityLogger->log(
            'public_report.payment_requirement_updated',
            $paymentRequired
                ? 'Le paiement est désormais requis avant l’enregistrement d’un signalement.'
                : 'Les signalements sont désormais enregistrés sans paiement.',
            $setting,
            [
                'payment_required_before' => $before,
                'payment_required_after' => $paymentRequired,
            ],
            $request,
            $request->user(),
        );

        return back()->with('success', $paymentRequired
            ? 'Le paiement est de nouveau requis avant l’enregistrement d’un signalement.'
            : 'Les nouveaux signalements seront désormais enregistrés immédiatement, sans paiement.');
    }
}
