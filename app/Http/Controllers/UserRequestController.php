<?php

namespace App\Http\Controllers;

use App\Services\Requests\RequestTextParser;
use App\Models\SystemSetting;
use App\Models\Request as RequestModel;
use App\Models\RequestItem;
use App\Models\Category;
use App\Models\ProductType;
use App\Models\ApplicationDomain;
use App\Models\ReportAccess;
use App\Models\Report;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class UserRequestController extends Controller
{
    private RequestTextParser $parseService;

    public function __construct(RequestTextParser $parseService)
    {
        $this->parseService = $parseService;
    }

    /**
     * Страница создания заявки
     */
    public function create()
    {
        $user = Auth::user();

        // Личный режим (05.12.2026): заявки уходят от имени организации пользователя с выделенного ему ящика — нужны
        // данные организации (ящик система выдаст сама при отправке первой заявки). Анонимный режим — ничего не нужно.
        if (!$this->organizationReady($user)) {
            return redirect()->route('cabinet.settings')
                ->with('error', 'Чтобы отправлять заявки от имени вашей организации, заполните её данные: название, ИНН, адрес, контактное лицо и телефон. Почтовый ящик для рассылки система выделит автоматически.');
        }

        // Получаем информацию о тарифе и лимитах
        $tariff = $user->getActiveTariff();
        $limitsInfo = app(\App\Services\TariffService::class)->getUserLimitsInfo($user);

        // Определяем цену за позицию с учетом лимитов
        $pricePerItem = 0;
        if ($tariff) {
            // Если есть лимит и он исчерпан - берем цену сверх лимита
            if ($limitsInfo['items_limit'] !== null && $limitsInfo['items_used'] >= $limitsInfo['items_limit']) {
                $pricePerItem = (float) $tariff->tariffPlan->price_per_item_over_limit;
            }
            // Если лимит не исчерпан или безлимитный тариф - цена 0
        } else {
            // Нет тарифа - используем системную настройку
            $pricePerItem = (float) SystemSetting::get('price_per_item', 50);
        }

        $categories = Category::getActiveForSelect();
        $productTypes = ProductType::getActiveWithStatus();
        $applicationDomains = ApplicationDomain::getActiveWithStatus();

        return view('requests.create', [
            'user' => $user,
            'pricePerItem' => $pricePerItem,
            'availableBalance' => $user->available_balance,
            'categories' => $categories,
            'productTypes' => $productTypes,
            'applicationDomains' => $applicationDomains,
            'limitsInfo' => $limitsInfo,
        ]);
    }

    /**
     * AJAX: Запуск асинхронного разбора текста заявки (ИИ)
     */
    public function parse(Request $request)
    {
        $request->validate([
            'text' => 'required|string|min:3|max:10000'
        ]);

        $result = $this->parseService->parseRequestAsync(
            $request->text,
            Auth::id()
        );

        return response()->json($result);
    }

    /**
     * AJAX: Проверка статуса парсинга
     */
    public function parseStatus(Request $request)
    {
        $validated = $request->validate([
            'task_id' => 'required|string'
        ]);

        $result = $this->parseService->getTaskStatus($validated['task_id']);

        // Добавляем информацию о стоимости после успешного парсинга
        if (($result['status'] ?? '') === 'completed' && ($result['success'] ?? false)) {
            $user = Auth::user();
            $tariff = $user->getActiveTariff();
            $limitsInfo = app(\App\Services\TariffService::class)->getUserLimitsInfo($user);

            // Определяем цену за позицию с учетом лимитов
            $pricePerItem = 0;
            if ($tariff) {
                // Если есть лимит и он исчерпан - берем цену сверх лимита
                if ($limitsInfo['items_limit'] !== null && $limitsInfo['items_used'] >= $limitsInfo['items_limit']) {
                    $pricePerItem = (float) $tariff->tariffPlan->price_per_item_over_limit;
                }
            } else {
                // Нет тарифа - используем системную настройку
                $pricePerItem = (float) SystemSetting::get('price_per_item', 50);
            }

            $itemsCount = count($result['items'] ?? []);
            $totalCost = $itemsCount * $pricePerItem;
            $availableBalance = $user->available_balance;

            $result['cost_info'] = [
                'price_per_item' => $pricePerItem,
                'items_count' => $itemsCount,
                'total_cost' => $totalCost,
                'available_balance' => $availableBalance,
                'can_afford' => $availableBalance >= $totalCost
            ];

            // Если были созданы новые категории - вернуть обновленные списки
            if ($result['has_new_classifications'] ?? false) {
                $result['updated_product_types'] = ProductType::getActiveWithStatus();
                $result['updated_application_domains'] = ApplicationDomain::getActiveWithStatus();
            }
        }

        return response()->json($result);
    }

    /**
     * AJAX: Создание заявки
     */
    public function store(Request $request)
    {
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string|max:500',
            'items.*.quantity' => 'required|integer|min:1|max:9999',
            'items.*.unit' => 'nullable|string|max:50',
            'items.*.brand' => 'nullable|string|max:100',
            'items.*.article' => 'nullable|string|max:100',
            'items.*.category' => 'nullable|string|max:100',
            'items.*.product_type_id' => 'nullable|integer',
            'items.*.domain_id' => 'nullable|integer',
        ]);

        $user = Auth::user();

        // Личный режим — нужны данные организации (ящик выдаётся автоматически, PersonalSenders).
        if (!$this->organizationReady($user)) {
            return response()->json([
                'success' => false,
                'error' => 'no_sender',
                'message' => 'Заполните данные организации в настройках кабинета',
            ], 400);
        }

        // Расчёт стоимости с учетом тарифа
        $itemsCount = count($request->items);
        $tariff = $user->getActiveTariff();
        $totalCost = 0;

        if ($tariff) {
            $limitsInfo = app(\App\Services\TariffService::class)->getUserLimitsInfo($user);
            $itemsUsed = $limitsInfo['items_used'] ?? 0;
            $itemsLimit = $limitsInfo['items_limit'];

            // Рассчитываем стоимость только за позиции из ТЕКУЩЕЙ заявки, которые выходят за лимит
            if ($itemsLimit !== null) {
                // Сколько позиций осталось в лимите
                $remainingLimit = max(0, $itemsLimit - $itemsUsed);

                // Из текущей заявки сколько позиций сверх лимита
                if ($itemsCount > $remainingLimit) {
                    $itemsOverLimit = $itemsCount - $remainingLimit;
                    $totalCost = $itemsOverLimit * $tariff->tariffPlan->price_per_item_over_limit;
                }
            }
            // Если безлимитный тариф - totalCost остается 0
        } else {
            // Нет тарифа - используем системную настройку
            $pricePerItem = (float) SystemSetting::get('price_per_item', 50);
            $totalCost = $itemsCount * $pricePerItem;
        }

        // Проверка баланса
        if ($totalCost > 0 && !$user->canAfford($totalCost)) {
            return response()->json([
                'success' => false,
                'error' => 'insufficient_balance',
                'message' => "Недостаточно средств. Требуется: {$totalCost} руб., доступно: {$user->available_balance} руб.",
                'required' => $totalCost,
                'available' => $user->available_balance
            ], 400);
        }

        // Создаём заявку в транзакции
        try {
            $result = DB::transaction(function () use ($user, $request, $itemsCount, $totalCost, $tariff) {

                // 1. Генерируем номер заявки
                $requestNumber = 'REQ-' . date('Ymd') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);

                // 2. Формируем title
                $firstItem = $request->items[0];
                $title = $itemsCount === 1
                    ? $firstItem['name']
                    : "Заявка на {$itemsCount} позиций";

                // 3. Создаём заявку
                $newRequest = RequestModel::create([
                    'user_id' => $user->id,
                    'client_organization_id' => $user->client_organization_id,
                    'code' => $requestNumber,
                    'request_number' => $requestNumber,
                    'title' => mb_substr($title, 0, 255),
                    'status' => RequestModel::STATUS_PENDING,
                    'is_customer_request' => 1,
                    'total_items' => $itemsCount,
                    'items_count' => $itemsCount,
                    'notes' => 'Создано через личный кабинет iqot.ru',
                ]);

                // 4. Создаём позиции заявки
                $positionNumber = 1;
                foreach ($request->items as $item) {
                    RequestItem::create([
                        'request_id' => $newRequest->id,
                        'position_number' => $positionNumber++,
                        'name' => $item['name'],
                        'brand' => $item['brand'] ?? null,
                        'article' => $item['article'] ?? null,
                        'quantity' => $item['quantity'],
                        'unit' => $item['unit'] ?? 'шт.',
                        'category' => $item['category'] ?? 'Другое',
                        'product_type_id' => $item['product_type_id'] ?? null,
                        'domain_id' => $item['domain_id'] ?? null,
                        'type_confidence' => $item['type_confidence'] ?? null,
                        'domain_confidence' => $item['domain_confidence'] ?? null,
                        'classification_needs_review' => $item['needs_review'] ?? false,
                    ]);
                }

                // 5. Замораживаем средства (если есть стоимость)
                if ($totalCost > 0) {
                    $user->holdBalance($totalCost, $newRequest->id, "Заморозка для заявки {$requestNumber}");
                }

                // 6. Увеличиваем счетчик использованных позиций в тарифе
                if ($tariff) {
                    $tariff->useItems($itemsCount);
                }

                return [
                    'request_id' => $newRequest->id,
                    'request_number' => $requestNumber,
                    'items_count' => $itemsCount,
                    'total_cost' => $totalCost,
                ];
            });

            // Ручные позиции без типа товара — классифицируем в фоне, чтобы модератор видел тип до одобрения (09.12.2026).
            \App\Jobs\ClassifyRequestItemsJob::dispatch((int) $result['request_id']);

            return response()->json([
                'success' => true,
                'request_id' => $result['request_id'],
                'request_number' => $result['request_number'],
                'items_count' => $result['items_count'],
                'total_cost' => $result['total_cost'],
                'message' => 'Заявка успешно создана'
            ]);

        } catch (\Exception $e) {
            \Log::error('Request creation failed', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'error' => 'creation_failed',
                'message' => 'Ошибка при создании заявки'
            ], 500);
        }
    }

    /**
     * AJAX: Проверка баланса
     */
    public function checkBalance()
    {
        $user = Auth::user();
        $heldAmount = $user->held_balance;

        return response()->json([
            'success' => true,
            'total_balance' => (float) $user->balance,
            'held_amount' => (float) $heldAmount,
            'available_balance' => $user->available_balance
        ]);
    }

    /**
     * Список заявок пользователя
     */
    public function index(\Illuminate\Http\Request $httpRequest)
    {
        $user = Auth::user();
        $sourceFilter = $httpRequest->query('source', 'all'); // all | web | api

        $requests = $user->requests()
            ->with(['items', 'balanceHold.charges'])
            ->orderByDesc('created_at')
            ->paginate(20);

        // Загружаем актуальные данные из основной БД для синхронизированных заявок
        $externalRequests = [];
        $syncedRequestIds = $requests->filter(fn($r) => $r->synced_to_main_db && $r->main_db_request_id)
            ->pluck('main_db_request_id')
            ->toArray();

        if (!empty($syncedRequestIds)) {
            $externalRequests = \App\Models\ExternalRequest::whereIn('id', $syncedRequestIds)
                ->get()
                ->keyBy('id');
        }

        // API-заявки пользователя (через api_client).
        $apiSubmissions = collect();
        $apiCounts = 0;
        $apiClient = \App\Models\Api\ApiClient::query()->where('user_id', $user->id)->first();
        if ($apiClient) {
            $apiSubmissions = \App\Models\Api\ApiSubmission::query()
                ->where('api_client_id', $apiClient->id)
                ->orderByDesc('id')
                ->limit(50)
                ->get();
            $apiCounts = $apiSubmissions->count();
        }

        $webCounts = $requests->total();

        return view('cabinet.requests.index', compact(
            'requests',
            'externalRequests',
            'apiSubmissions',
            'sourceFilter',
            'webCounts',
            'apiCounts'
        ));
    }

    /**
     * Просмотр заявки
     */
    public function show($id)
    {
        $request = Auth::user()->requests()
            ->with(['items', 'balanceHold'])
            ->findOrFail($id);

        // Если заявка синхронизирована, получаем данные из основной БД
        $externalRequest = null;
        if ($request->synced_to_main_db && $request->main_db_request_id) {
            $externalRequest = \App\Models\ExternalRequest::with(['items', 'clientOrganization'])
                ->find($request->main_db_request_id);
        }

        return view('cabinet.requests.show', compact('request', 'externalRequest'));
    }

    /**
     * Просмотр отчета по заявке
     */
    public function showReport($id)
    {
        $user = Auth::user();

        // Получаем заявку пользователя
        $request = $user->requests()->findOrFail($id);

        // Проверяем, что заявка синхронизирована с главной БД
        if (!$request->synced_to_main_db || !$request->main_db_request_id) {
            return redirect()->route('cabinet.my.requests.show', $id)
                ->with('error', 'Отчет еще не готов. Заявка находится на модерации.');
        }

        // Получаем заявку из БД reports по request_number (как это делает админ)
        $externalRequest = \App\Models\ExternalRequest::with([
            'items' => function ($query) {
                $query->orderBy('position_number');
            },
            'items.offers' => function ($query) {
                $query->whereIn('status', ['received', 'processed'])
                      ->whereNotNull('price_per_unit')
                      ->orderByRaw('CASE WHEN currency = "RUB" THEN price_per_unit ELSE price_per_unit * 100 END')
                      ->orderBy('price_per_unit', 'asc');
            },
            'items.offers.supplier'
        ])->where('request_number', $request->request_number)->first();

        if (!$externalRequest) {
            return redirect()->route('cabinet.my.requests.show', $id)
                ->with('error', 'Отчет не найден. Возможно, заявка еще обрабатывается.');
        }

        // Пользователь НЕ должен платить за доступ к своей собственной заявке
        // Списание происходит только за чужие отчеты (которые открываются через /cabinet/items/{id})

        return view('requests.report', compact('externalRequest', 'request'));
    }

    /**
     * Генерация PDF отчета по заявке
     */
    public function generatePdfReport($id)
    {
        $user = Auth::user();
        $request = $user->requests()->findOrFail($id);

        // Проверяем, что заявка синхронизирована с главной БД
        if (!$request->synced_to_main_db || !$request->main_db_request_id) {
            return back()->with('error', 'Генерация PDF доступна только для обработанных заявок.');
        }

        // Проверяем тарифный план
        $tariff = $user->getActiveTariff();
        if (!$tariff || !$tariff->tariffPlan->canGeneratePdfReports()) {
            return back()->with('error', 'Генерация PDF отчетов не доступна в вашем тарифном плане.');
        }

        // Определяем название организации для PDF
        $customerName = 'Аноним';
        if ($user->clientOrganization) {
            $customerName = $user->clientOrganization->name;
        }

        try {
            app(\App\Services\Reports\RequestPdfReport::class)->generate((int) $request->main_db_request_id, (int) $request->id, $user->id, $customerName);
        } catch (\Throwable $e) {
            \Log::error('PDF report failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);

            return back()->with('error', 'Не удалось сформировать PDF отчет. Попробуйте позже.');
        }

        return back()->with('success', 'PDF отчет сформирован — можно скачать.');
    }

    /**
     * Скачать PDF отчет
     */
    public function downloadPdfReport($id)
    {
        $user = Auth::user();
        $request = $user->requests()->findOrFail($id);

        // Находим готовый отчет по request_id
        $report = Report::where('request_id', $request->id)
            ->where('status', 'ready')
            ->whereNotNull('pdf_content')
            ->first();

        if (!$report) {
            return back()->with('error', 'PDF отчет не найден или еще не готов.');
        }

        // Проверяем срок истечения
        if ($report->pdf_expires_at && $report->pdf_expires_at->isPast()) {
            return back()->with('error', 'Срок действия PDF истек. Запустите генерацию повторно.');
        }

        // Отдаем PDF (декодируем из base64)
        $pdfContent = base64_decode($report->pdf_content);
        return response($pdfContent)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . basename($report->file_path) . '"');
    }

    /**
     * Скачать комплект: PDF-отчёт + документы из ответов поставщиков (КП, счета) одним ZIP.
     */
    public function downloadPackReport($id)
    {
        $request = Auth::user()->requests()->findOrFail($id);
        $report = Report::where('request_id', $request->id)->where('status', 'ready')->whereNotNull('pdf_content')->first();
        if (!$request->main_db_request_id || !$report || ($report->pdf_expires_at && $report->pdf_expires_at->isPast())) {
            return back()->with('error', 'Сначала сформируйте PDF отчет.');
        }
        $zip = app(\App\Services\Reports\RequestPdfReport::class)->pack($report, (int) $request->main_db_request_id);
        $name = preg_replace('/\.pdf$/i', '', basename((string) $report->file_path)) . '-komplekt.zip';

        return response()->download($zip, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** Личный режим: организация пользователя заведена в reports (из настроек кабинета); анонимный — всегда готов. */
    private function organizationReady($user): bool
    {
        if (\App\Services\Senders\PersonalSenders::mode($user) === \App\Services\Senders\PersonalSenders::MODE_ANONYMOUS) {
            return true;
        }

        return app(\App\Services\Senders\PersonalSenders::class)->syncOrganization($user) !== null;
    }
}
