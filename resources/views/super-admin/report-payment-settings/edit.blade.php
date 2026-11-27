@extends('super-admin.layouts.app')

@section('title', config('app.name').' | Paiement des signalements')
@section('page-title', 'Paiement des signalements')
@section('page-description', 'Définir si un paiement est nécessaire avant l’enregistrement d’un nouveau signalement public.')

@section('header-badges')
    <span class="badge-soft">{{ $setting->payment_required ? 'Paiement requis' : 'Signalements gratuits' }}</span>
@endsection

@section('content')
    <section class="panel-card" style="max-width: 780px;">
        <div class="d-flex align-items-start gap-3 mb-4">
            <div class="nav-icon" style="background: rgba(255, 161, 23, .18); color: #9a5a00;">PY</div>
            <div>
                <div class="fw-bold mb-1">Règle appliquée aux nouveaux signalements</div>
                <div class="text-secondary small">Les paiements historiques, les cartes privilèges et les déclarations de dommages ne sont pas concernés par ce réglage.</div>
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

            <div class="alert alert-warning small mb-4">
                Ce changement s’applique uniquement aux nouveaux signalements. Les sessions de paiement déjà créées restent consultables et peuvent être traitées normalement.
            </div>

            <div class="d-flex gap-2 flex-wrap">
                <button type="submit" class="btn btn-dark">Enregistrer</button>
                <a href="{{ route('super-admin.public-reports.index') }}" class="btn btn-outline-secondary">Retour aux signalements</a>
            </div>
        </form>
    </section>
@endsection
