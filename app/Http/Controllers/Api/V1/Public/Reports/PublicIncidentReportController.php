<?php

namespace App\Http\Controllers\Api\V1\Public\Reports;

use App\Domain\Payments\Actions\InitiateDamageDeclarationFineoPaymentAction;
use App\Domain\Payments\Actions\InitiateIncidentReportFineoPaymentAction;
use App\Domain\Payments\Enums\PaymentStatus;
use App\Domain\Reports\Actions\CreateIncidentReportAction;
use App\Domain\Reports\Actions\PersistIncidentReportDamageAction;
use App\Domain\Reports\Enums\IncidentReportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Public\Reports\StoreIncidentReportDamageRequest;
use App\Http\Requests\Api\V1\Public\Reports\StoreIncidentReportRequest;
use App\Http\Requests\Api\V1\Public\Reports\UpdateIncidentReportDamageRequest;
use App\Http\Resources\Api\V1\Public\Payments\IncidentReportPaymentSessionResource;
use App\Http\Resources\Api\V1\Public\Reports\IncidentReportDamageResource;
use App\Http\Resources\Api\V1\Public\Reports\IncidentReportResource;
use App\Models\Application;
use App\Models\IncidentReport;
use App\Models\PublicUser;
use App\Models\PurchaseReceipt;
use App\Models\ReportPaymentSetting;
use App\Services\Notifications\IncidentReportNotificationService;
use App\Services\WasabiService;
use App\Support\Api\ApiResponse;
use App\Support\Audit\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Throwable;

class PublicIncidentReportController extends Controller
{
    public function __construct(private readonly WasabiService $wasabiService) {}

    public function index(Request $request)
    {
        $reports = IncidentReport::query()
            ->with(['application', 'organization', 'meter.organization', 'country', 'city', 'commune', 'purchaseReceipt', 'payments.pricingRule'])
            ->where('public_user_id', $request->user('public_api')->id)
            ->availableForProcessing()
            ->latest('id')
            ->get();

        return ApiResponse::success([
            'reports' => IncidentReportResource::collection($reports),
        ]);
    }

    public function monthlyCategoryStats(Request $request)
    {
        $currentMonth = CarbonImmutable::now()->startOfMonth();
        $previousMonth = $currentMonth->subMonth();
        $allPaidStats = $this->paidCategoryStatsPayload();
        $previousMonthStats = $this->monthlyCategoryStatsPayload($previousMonth);
        $currentMonthStats = $this->monthlyCategoryStatsPayload($currentMonth);

        return ApiResponse::success([
            'total_reports' => $allPaidStats['total_reports'],
            'categories' => $allPaidStats['categories'],
            'previous_month' => $previousMonthStats,
            'current_month' => $currentMonthStats,
        ]);
    }

    public function monthlyCategoryReports(Request $request, Application $application)
    {
        $currentMonth = CarbonImmutable::now()->startOfMonth();
        $previousMonth = $currentMonth->subMonth();
        $period = (string) $request->query('period', 'all');
        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);

        $reports = IncidentReport::query()
            ->with(['application', 'organization', 'meter.organization', 'country', 'city', 'commune', 'purchaseReceipt', 'payments.pricingRule'])
            ->where('application_id', $application->id)
            ->availableForProcessing()
            ->when($period === 'previous', fn ($query) => $query->whereBetween('created_at', [$previousMonth->startOfMonth(), $previousMonth->endOfMonth()]))
            ->when($period === 'current', fn ($query) => $query->whereBetween('created_at', [$currentMonth->startOfMonth(), $currentMonth->endOfMonth()]))
            ->latest('id')
            ->paginate($perPage)
            ->withQueryString();

        return ApiResponse::success([
            'category' => [
                'id' => $application->id,
                'code' => $application->code,
                'name' => $application->name,
            ],
            'period' => [
                'code' => in_array($period, ['previous', 'current'], true) ? $period : 'all_paid',
                'date_from' => $period === 'previous'
                    ? $previousMonth->startOfMonth()->toDateString()
                    : ($period === 'current' ? $currentMonth->startOfMonth()->toDateString() : null),
                'date_to' => $period === 'previous'
                    ? $previousMonth->endOfMonth()->toDateString()
                    : ($period === 'current' ? $currentMonth->endOfMonth()->toDateString() : null),
                'payment_status' => 'paid_or_not_required',
            ],
            'total_reports' => $reports->total(),
            'reports' => IncidentReportResource::collection($reports->getCollection()),
            'pagination' => [
                'current_page' => $reports->currentPage(),
                'last_page' => $reports->lastPage(),
                'per_page' => $reports->perPage(),
                'total' => $reports->total(),
            ],
        ]);
    }

    public function store(
        StoreIncidentReportRequest $request,
        InitiateIncidentReportFineoPaymentAction $action,
        CreateIncidentReportAction $createIncidentReportAction,
        IncidentReportNotificationService $notificationService,
        ActivityLogger $activityLogger,
    )
    {
        $attributes = $request->validated();
        unset($attributes['signal_attachment']);

        $publicUser = $request->user('public_api');

        if (! ReportPaymentSetting::isPaymentRequired()) {
            return $this->storeWithoutPayment(
                $request,
                $createIncidentReportAction,
                $notificationService,
                $activityLogger,
                $publicUser,
                $attributes,
            );
        }

        $activityLogger->log(
            'public.report.payment_session_started',
            'Début d’initialisation du paiement pour un signalement public.',
            IncidentReport::class,
            [
                'payload' => $this->reportPayloadForLog($attributes),
                'signal_attachment' => $this->uploadedFileForLog($request->file('signal_attachment')),
            ],
            $request,
            $publicUser,
            'public'
        );

        try {
            $paymentSession = $action->handle(
                $publicUser,
                $attributes,
                $request->file('signal_attachment')
            );

            $activityLogger->log(
                'public.report.payment_session_created',
                'Initialisation du paiement FineoPay pour un signalement public.',
                $paymentSession,
                [
                    'sync_ref' => $paymentSession->sync_ref,
                    'status' => $paymentSession->status,
                    'amount' => $paymentSession->amount,
                    'currency' => $paymentSession->currency,
                    'provider' => $paymentSession->provider,
                    'payload' => $this->reportPayloadForLog($attributes),
                    'signal_attachment' => $this->uploadedFileForLog($request->file('signal_attachment')),
                    'stored_signal_attachment' => $paymentSession->signal_attachment,
                ],
                $request,
                $publicUser,
                'public'
            );
        } catch (Throwable $exception) {
            $activityLogger->log(
                'public.report.payment_session_failed',
                'Échec d’initialisation du paiement pour un signalement public.',
                IncidentReport::class,
                [
                    'error' => $this->exceptionForLog($exception),
                    'payload' => $this->reportPayloadForLog($attributes),
                    'signal_attachment' => $this->uploadedFileForLog($request->file('signal_attachment')),
                ],
                $request,
                $publicUser,
                'public'
            );

            throw $exception;
        }

        return ApiResponse::success([
            'payment_required' => true,
            'payment_session' => new IncidentReportPaymentSessionResource($paymentSession),
            'checkout_link' => $paymentSession->checkout_link,
        ], 'Lien de paiement généré avec succès. Le signalement sera enregistré après paiement.', 201);
    }

    public function show(Request $request, IncidentReport $report)
    {
        abort_unless((int) $report->public_user_id === (int) $request->user('public_api')->id, 404);
        $report->load(['application', 'organization', 'meter.organization', 'country', 'city', 'commune', 'purchaseReceipt', 'payments.pricingRule']);

        return ApiResponse::success([
            'report' => new IncidentReportResource($report),
        ]);
    }

    public function damages(Request $request)
    {
        $damages = IncidentReport::query()
            ->with(['application', 'organization', 'purchaseReceipt', 'reparationCase'])
            ->where('public_user_id', $request->user('public_api')->id)
            ->whereNotNull('damage_declared_at')
            ->when($request->filled('resolution_status'), fn ($query) => $query->where('damage_resolution_status', (string) $request->string('resolution_status')))
            ->latest('damage_declared_at')
            ->latest('id')
            ->get();

        return ApiResponse::success([
            'damages' => IncidentReportDamageResource::collection($damages),
        ]);
    }

    public function confirmResolution(Request $request, IncidentReport $report, ActivityLogger $activityLogger)
    {
        abort_unless((int) $report->public_user_id === (int) $request->user('public_api')->id, 404);
        abort_unless($report->status !== IncidentReportStatus::Rejected->value, 422, 'Ce signalement ne peut pas être confirmé car il a été rejeté.');
        abort_unless($report->resolution_confirmation_status !== 'confirmed', 422, 'La résolution de ce signalement a déjà été confirmée.');

        $isValidatedByAi = $report->status === IncidentReportStatus::Resolved->value && $report->resolved_at !== null;

        $report->update([
            'status' => IncidentReportStatus::Resolved->value,
            'resolution_confirmation_status' => 'confirmed',
            'resolution_confirmed_at' => now(),
            'resolution_confirmed_without_ai_validation' => ! $isValidatedByAi,
        ]);

        $report->load(['application', 'organization', 'meter.organization', 'country', 'city', 'commune', 'purchaseReceipt', 'payments.pricingRule']);

        $activityLogger->log(
            'public.report.resolution_confirmed',
            'Confirmation de résolution d’un signalement par l’usager.',
            $report,
            [
                'reference' => $report->reference,
                'status' => $report->status,
                'resolution_confirmation_status' => $report->resolution_confirmation_status,
                'resolution_confirmed_without_ai_validation' => $report->resolution_confirmed_without_ai_validation,
            ],
            $request
        );

        return ApiResponse::success([
            'report' => new IncidentReportResource($report),
        ], 'La résolution du signalement a été confirmée.');
    }

    public function storeDamage(
        StoreIncidentReportDamageRequest $request,
        IncidentReport $report,
        InitiateDamageDeclarationFineoPaymentAction $action,
        PersistIncidentReportDamageAction $persistDamageAction,
        ActivityLogger $activityLogger,
    )
    {
        return $this->handleDamageDeclaration($request, $report, $action, $persistDamageAction, $activityLogger);
    }

    public function storeDamageFromBody(
        StoreIncidentReportDamageRequest $request,
        InitiateDamageDeclarationFineoPaymentAction $action,
        PersistIncidentReportDamageAction $persistDamageAction,
        ActivityLogger $activityLogger,
    )
    {
        $reportId = $request->validated('report_id');

        if (! $reportId) {
            throw ValidationException::withMessages([
                'report_id' => ['Le champ report_id est requis.'],
            ]);
        }

        $report = IncidentReport::query()->findOrFail($reportId);

        return $this->handleDamageDeclaration($request, $report, $action, $persistDamageAction, $activityLogger);
    }

    public function updateDamage(UpdateIncidentReportDamageRequest $request, IncidentReport $report, ActivityLogger $activityLogger)
    {
        abort_unless((int) $report->public_user_id === (int) $request->user('public_api')->id, 404);

        if ($report->damage_declared_at === null) {
            throw ValidationException::withMessages([
                'report_id' => ['Aucun dommage n’est encore enregistré pour ce signalement.'],
            ]);
        }

        $attributes = $request->validated();
        $purchaseReceipt = $this->resolveDamagePurchaseReceipt($request, $attributes);
        $payload = [];

        foreach (['damage_summary', 'damage_amount_estimated', 'damage_notes'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $payload[$field] = $attributes[$field];
            }
        }

        if ($purchaseReceipt instanceof PurchaseReceipt) {
            $payload['purchase_receipt_id'] = $purchaseReceipt->id;
        } elseif (array_key_exists('purchase_receipt_id', $attributes)) {
            $payload['purchase_receipt_id'] = null;
        }

        if ($payload !== []) {
            $report->update($payload);
        }

        $report->load(['application', 'organization', 'meter.organization', 'country', 'city', 'commune', 'purchaseReceipt', 'payments.pricingRule']);

        $activityLogger->log(
            'public.report.damage_updated',
            'Mise à jour d’un dommage par l’usager.',
            $report,
            [
                'reference' => $report->reference,
                'damage_amount_estimated' => $report->damage_amount_estimated,
                'purchase_receipt_id' => $report->purchase_receipt_id,
            ],
            $request
        );

        return ApiResponse::success([
            'report' => new IncidentReportResource($report),
            'damage' => new IncidentReportDamageResource($report),
        ], 'Dommage mis à jour avec succès.');
    }

    private function handleDamageDeclaration(
        StoreIncidentReportDamageRequest $request,
        IncidentReport $report,
        InitiateDamageDeclarationFineoPaymentAction $action,
        PersistIncidentReportDamageAction $persistDamageAction,
        ActivityLogger $activityLogger,
    )
    {
        if (! ReportPaymentSetting::isDamagePaymentRequired()) {
            return $this->storeDamageWithoutPayment($request, $report, $persistDamageAction, $activityLogger);
        }

        return $this->initiateDamagePayment($request, $report, $action, $activityLogger);
    }

    private function initiateDamagePayment(StoreIncidentReportDamageRequest $request, IncidentReport $report, InitiateDamageDeclarationFineoPaymentAction $action, ActivityLogger $activityLogger)
    {
        $attributes = $request->validated();
        $damageAttachmentFile = $request->file('damage_attachment');
        $purchaseReceipt = $this->resolveDamagePurchaseReceipt($request, $attributes);

        if (! $damageAttachmentFile) {
            throw ValidationException::withMessages([
                'damage_attachment' => ['Le justificatif du dommage est requis.'],
            ]);
        }

        if ($purchaseReceipt instanceof PurchaseReceipt) {
            $attributes['purchase_receipt_id'] = $purchaseReceipt->id;
        }

        unset($attributes['receipt_material_name'], $attributes['receipt_purchase_date'], $attributes['receipt_amount'], $attributes['receipt_attachment']);

        $paymentSession = $action->handle(
            $request->user('public_api'),
            $report,
            $attributes,
            $damageAttachmentFile
        );

        $activityLogger->log(
            'public.damage.payment_session_created',
            'Initialisation du paiement FineoPay pour une déclaration de dommage.',
            $paymentSession,
            [
                'sync_ref' => $paymentSession->sync_ref,
                'incident_report_id' => $paymentSession->incident_report_id,
                'status' => $paymentSession->status,
                'amount' => $paymentSession->amount,
                'currency' => $paymentSession->currency,
                'provider' => $paymentSession->provider,
            ],
            $request
        );

        return ApiResponse::success([
            'payment_required' => true,
            'payment_session' => new IncidentReportPaymentSessionResource($paymentSession),
            'checkout_link' => $paymentSession->checkout_link,
        ], 'Lien de paiement généré avec succès. Le dommage sera enregistré après paiement.', 201);
    }

    private function storeDamageWithoutPayment(
        StoreIncidentReportDamageRequest $request,
        IncidentReport $report,
        PersistIncidentReportDamageAction $persistDamageAction,
        ActivityLogger $activityLogger,
    ) {
        $attributes = $request->validated();
        $damageAttachmentFile = $request->file('damage_attachment');

        if (! $damageAttachmentFile) {
            throw ValidationException::withMessages([
                'damage_attachment' => ['Le justificatif du dommage est requis.'],
            ]);
        }

        $publicUser = $request->user('public_api');
        $persistDamageAction->validateForPayment($publicUser, $report);
        $purchaseReceipt = $this->resolveDamagePurchaseReceipt($request, $attributes);

        if ($purchaseReceipt instanceof PurchaseReceipt) {
            $attributes['purchase_receipt_id'] = $purchaseReceipt->id;
        }

        unset($attributes['receipt_material_name'], $attributes['receipt_purchase_date'], $attributes['receipt_amount'], $attributes['receipt_attachment']);

        $damageAttachment = null;

        try {
            $path = $this->wasabiService->uploadFile(
                $damageAttachmentFile,
                trim((string) config('wasabi.report_damage_directory', 'reports/damages'), '/').'/'.$report->id,
                'damage'
            );

            if (! $path) {
                throw ValidationException::withMessages([
                    'damage_attachment' => ['Impossible de téléverser le justificatif du dommage sur le stockage distant.'],
                ]);
            }

            $damageAttachment = [
                'name' => $damageAttachmentFile->getClientOriginalName() ?: 'justificatif-dommage',
                'mime_type' => $damageAttachmentFile->getMimeType() ?: 'application/octet-stream',
                'size' => $damageAttachmentFile->getSize(),
                'path' => $path,
            ];

            $report = $persistDamageAction->handle(
                $publicUser,
                $report,
                $attributes,
                $damageAttachment,
                $request,
            );
        } catch (Throwable $exception) {
            if ($damageAttachment !== null) {
                $this->wasabiService->deleteFile($damageAttachment['path']);
            }

            throw $exception;
        }

        $activityLogger->log(
            'public.damage.declared_without_payment',
            'Déclaration d’un dommage enregistrée sans paiement.',
            $report,
            [
                'reference' => $report->reference,
                'damage_amount_estimated' => $report->damage_amount_estimated,
                'has_active_privilege_card' => true,
            ],
            $request,
            $publicUser,
            'public'
        );

        return ApiResponse::success([
            'payment_required' => false,
            'payment_session' => null,
            'checkout_link' => null,
            'report' => new IncidentReportResource($report),
            'damage' => new IncidentReportDamageResource($report),
        ], 'Le dommage a été enregistré avec succès.', 201);
    }

    private function storeWithoutPayment(
        StoreIncidentReportRequest $request,
        CreateIncidentReportAction $createIncidentReportAction,
        IncidentReportNotificationService $notificationService,
        ActivityLogger $activityLogger,
        PublicUser $publicUser,
        array $attributes,
    ) {
        $activityLogger->log(
            'public.report.creation_started_without_payment',
            'Début de création d’un signalement public sans paiement.',
            IncidentReport::class,
            [
                'payload' => $this->reportPayloadForLog($attributes),
                'signal_attachment' => $this->uploadedFileForLog($request->file('signal_attachment')),
            ],
            $request,
            $publicUser,
            'public',
        );

        try {
            $report = $createIncidentReportAction->handle(
                $publicUser,
                $attributes,
                $request->file('signal_attachment'),
            );

            $report->update([
                'payment_status' => PaymentStatus::NotRequired->value,
                'paid_at' => null,
            ]);
            $report->load(['application', 'organization', 'meter.organization', 'country', 'city', 'commune', 'purchaseReceipt', 'payments.pricingRule']);

            $activityLogger->log(
                'public.report.created_without_payment',
                'Signalement public créé sans paiement.',
                $report,
                [
                    'reference' => $report->reference,
                    'application_id' => $report->application_id,
                    'organization_id' => $report->organization_id,
                    'signal_code' => $report->signal_code,
                    'signal_label' => $report->signal_label,
                ],
                $request,
                $publicUser,
                'public',
            );

            $notificationService->notifyInstitutionReportCreated($report);
            $notificationService->notifyCommunityReportCreated($report);
        } catch (Throwable $exception) {
            $activityLogger->log(
                'public.report.creation_failed_without_payment',
                'Échec de création d’un signalement public sans paiement.',
                IncidentReport::class,
                [
                    'error' => $this->exceptionForLog($exception),
                    'payload' => $this->reportPayloadForLog($attributes),
                    'signal_attachment' => $this->uploadedFileForLog($request->file('signal_attachment')),
                ],
                $request,
                $publicUser,
                'public',
            );

            throw $exception;
        }

        return ApiResponse::success([
            'payment_required' => false,
            'payment_session' => null,
            'checkout_link' => null,
            'report' => new IncidentReportResource($report),
        ], 'Le signalement a été enregistré avec succès.', 201);
    }

    private function monthlyCategoryStatsPayload(CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $end = $month->endOfMonth();
        $categories = $this->categoryStatsQuery()
            ->whereBetween('incident_reports.created_at', [$start, $end])
            ->get()
            ->map(fn ($row): array => $this->categoryStatsRow($row))
            ->values();

        return [
            'month' => $start->format('Y-m'),
            'label' => $start->locale('fr')->translatedFormat('F Y'),
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
            'total_reports' => (int) $categories->sum('reports_count'),
            'categories' => $categories->all(),
        ];
    }

    private function paidCategoryStatsPayload(): array
    {
        $categories = $this->categoryStatsQuery()
            ->get()
            ->map(fn ($row): array => $this->categoryStatsRow($row))
            ->values();

        return [
            'total_reports' => (int) $categories->sum('reports_count'),
            'categories' => $categories->all(),
        ];
    }

    private function categoryStatsQuery()
    {
        return IncidentReport::query()
            ->leftJoin('applications', 'applications.id', '=', 'incident_reports.application_id')
            ->availableForProcessing()
            ->selectRaw('incident_reports.application_id')
            ->selectRaw("COALESCE(applications.name, 'Sans catégorie') as category_name")
            ->selectRaw("COALESCE(applications.code, 'UNKNOWN') as category_code")
            ->selectRaw('COUNT(*) as reports_count')
            ->groupBy('incident_reports.application_id', 'applications.name', 'applications.code')
            ->orderByDesc('reports_count')
            ->orderBy('category_name');
    }

    private function categoryStatsRow($row): array
    {
        return [
            'application_id' => $row->application_id !== null ? (int) $row->application_id : null,
            'category_code' => $row->category_code,
            'category_name' => $row->category_name,
            'reports_count' => (int) $row->reports_count,
        ];
    }

    private function mergeMonthlyCategoryStats(array ...$categoryGroups): array
    {
        return collect($categoryGroups)
            ->flatten(1)
            ->groupBy(fn (array $category): string => (string) ($category['application_id'] ?? 'none'))
            ->map(function ($categories): array {
                $first = $categories->first();

                return [
                    'application_id' => $first['application_id'] ?? null,
                    'category_code' => $first['category_code'] ?? 'UNKNOWN',
                    'category_name' => $first['category_name'] ?? 'Sans catégorie',
                    'reports_count' => (int) $categories->sum('reports_count'),
                ];
            })
            ->sortByDesc('reports_count')
            ->values()
            ->all();
    }

    private function reportPayloadForLog(array $attributes): array
    {
        return collect($attributes)
            ->only([
                'meter_id',
                'application_id',
                'organization_type_id',
                'organization_id',
                'signal_code',
                'signal_sub_type_code',
                'occurred_at',
                'latitude',
                'longitude',
                'location_accuracy',
                'location_source',
            ])
            ->all();
    }

    private function uploadedFileForLog(mixed $file): array
    {
        if (! $file instanceof UploadedFile) {
            return ['present' => false];
        }

        return [
            'present' => true,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'client_mime_type' => $file->getClientMimeType(),
            'size' => $file->getSize(),
            'error' => $file->getError(),
            'error_label' => $this->uploadErrorLabel((int) $file->getError()),
        ];
    }

    private function exceptionForLog(Throwable $exception): array
    {
        $payload = [
            'type' => $exception::class,
            'message' => $exception->getMessage(),
        ];

        if ($exception instanceof ValidationException) {
            $payload['validation_errors'] = $exception->errors();
        }

        return $payload;
    }

    private function uploadErrorLabel(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_OK => 'Aucune erreur',
            UPLOAD_ERR_INI_SIZE => 'Le fichier dépasse upload_max_filesize',
            UPLOAD_ERR_FORM_SIZE => 'Le fichier dépasse la limite du formulaire',
            UPLOAD_ERR_PARTIAL => 'Le fichier a été envoyé partiellement',
            UPLOAD_ERR_NO_FILE => 'Aucun fichier reçu',
            UPLOAD_ERR_NO_TMP_DIR => 'Le dossier temporaire PHP est absent',
            UPLOAD_ERR_CANT_WRITE => 'Impossible d’écrire le fichier temporaire',
            UPLOAD_ERR_EXTENSION => 'Une extension PHP a interrompu l’upload',
            default => 'Erreur d’upload inconnue',
        };
    }

    private function resolveDamagePurchaseReceipt(Request $request, array $attributes): ?PurchaseReceipt
    {
        $user = $request->user('public_api');

        if (! empty($attributes['purchase_receipt_id'])) {
            $receipt = $user->purchaseReceipts()
                ->whereKey($attributes['purchase_receipt_id'])
                ->first();

            if ($receipt === null) {
                throw ValidationException::withMessages([
                    'purchase_receipt_id' => ['Le reçu sélectionné est introuvable pour cet usager.'],
                ]);
            }

            return $receipt;
        }

        $hasInlineReceipt = filled($attributes['receipt_material_name'] ?? null)
            || filled($attributes['receipt_purchase_date'] ?? null)
            || filled($attributes['receipt_amount'] ?? null)
            || $request->hasFile('receipt_attachment');

        if (! $hasInlineReceipt) {
            return null;
        }

        $receiptAttributes = [
            'material_name' => $attributes['receipt_material_name'],
            'purchase_date' => $attributes['receipt_purchase_date'],
            'amount' => $attributes['receipt_amount'],
        ];

        if ($request->hasFile('receipt_attachment')) {
            $receiptAttributes['attachment'] = $this->storeReceiptFile($request->file('receipt_attachment'), (string) $user->id);
        }

        return $user->purchaseReceipts()->create($receiptAttributes);
    }

    private function storeReceiptFile(UploadedFile $file, string $userId): array
    {
        $path = $this->wasabiService->uploadFile(
            $file,
            config('wasabi.purchase_receipt_directory', 'purchase-receipts').'/'.$userId,
            'receipt'
        );

        if (! $path) {
            throw ValidationException::withMessages([
                'receipt_attachment' => ['Impossible de téléverser le fichier du reçu sur le stockage distant.'],
            ]);
        }

        return [
            'name' => $file->getClientOriginalName() ?: 'recu-achat',
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
            'path' => $path,
        ];
    }
}
