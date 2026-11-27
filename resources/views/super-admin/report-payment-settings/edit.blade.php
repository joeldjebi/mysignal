@extends('super-admin.layouts.app')

@section('title', config('app.name').' | Règles de paiement')
@section('page-title', 'Règles de paiement')
@section('page-description', 'Définir séparément si un paiement est nécessaire pour les signalements et les déclarations de dommages.')

@section('header-badges')
    <span class="badge-soft">{{ $setting->payment_required ? 'Signalements payants' : 'Signalements gratuits' }}</span>
    <span class="badge-soft">{{ $setting->damage_payment_required ? 'Dommages payants' : 'Dommages gratuits' }}</span>
@endsection

@section('content')
    <section class="panel-card" style="max-width: 780px;">
        <div class="d-flex align-items-start gap-3 mb-4">
            <div class="nav-icon" style="background: rgba(255, 161, 23, .18); color: #9a5a00;">PY</div>
            <div>
                <div class="fw-bold mb-1">Règles appliquées aux nouveaux parcours</div>
                <div class="text-secondary small">Les paiements historiques et les cartes privilèges ne sont pas modifiés par ces réglages.</div>
            </div>
        </div>

        <form method="POST" action="{{ route('super-admin.report-payment-settings.update') }}">
            @csrf
            @method('PUT')

            <div class="border rounded-3 p-3 mb-4">
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" role="switch" name="payment_required" value="1" id="paymentRequired" @checked(old('payment_required', $setting->payment_required))>
                    <label class="form-check-label fw-semibold" for="paymentRequired">Exiger un paiement avant l’enregistrement d’un signalement</label>
                </div>
                <div class="small text-secondary">Lorsque cette option est désactivée, le signalement est créé immédiatement et transmis à l’institution. Aucun lien FineoPay n’est généré.</div>
            </div>

            <div class="border rounded-3 p-3 mb-4">
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" role="switch" name="damage_payment_required" value="1" id="damagePaymentRequired" @checked(old('damage_payment_required', $setting->damage_payment_required))>
                    <label class="form-check-label fw-semibold" for="damagePaymentRequired">Exiger un paiement avant l’enregistrement d’une déclaration de dommage</label>
                </div>
                <div class="small text-secondary">Lorsqu’elle est désactivée, la déclaration est enregistrée immédiatement. Dans tous les cas, elle reste réservée aux UP disposant d’au moins une carte privilège active et non expirée.</div>
            </div>

            <div class="alert alert-warning small mb-4">
                Ces changements s’appliquent uniquement aux nouveaux signalements et aux nouvelles déclarations de dommages. Les sessions déjà créées restent consultables et peuvent être traitées normalement.
            </div>

            <div class="d-flex gap-2 flex-wrap">
                <button type="submit" class="btn btn-dark">Enregistrer</button>
                <a href="{{ route('super-admin.public-reports.index') }}" class="btn btn-outline-secondary">Retour aux signalements</a>
            </div>
        </form>
    </section>
@endsection
