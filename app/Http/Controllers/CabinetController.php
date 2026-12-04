<?php

namespace App\Http\Controllers;

use App\Models\Request;
use App\Models\Supplier;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\View\View;

class CabinetController extends Controller
{
    /**
     * Дашборд личного кабинета
     */
    public function dashboard(): View
    {
        $user = auth()->user();

        $stats = [
            'total_requests' => $user->requests()->count(),
            'active_requests' => $user->requests()->whereIn('status', ['pending', 'sending', 'collecting'])->count(),
            'completed_requests' => $user->requests()->where('status', 'completed')->count(),
            'total_reports' => $user->reports()->count(),
        ];

        $recentRequests = $user->requests()
            ->with(['items', 'offers'])
            ->latest()
            ->take(5)
            ->get();

        $recentReports = $user->reports()
            ->where('status', 'ready')
            ->latest()
            ->take(5)
            ->get();

        // Получаем позиции, к которым у пользователя есть доступ
        // 1. Позиции, которые пользователь купил
        $purchasedItemIds = \App\Models\ItemPurchase::where('user_id', $user->id)
            ->pluck('item_id')
            ->toArray();

        // 2. Номера заявок пользователя (синхронизированных с основной БД)
        $userRequestNumbers = $user->requests()
            ->where('synced_to_main_db', true)
            ->whereNotNull('request_number')
            ->pluck('request_number')
            ->toArray();

        // Получаем позиции, к которым есть доступ (купленные или из своих заявок)
        $previewItems = \App\Models\ExternalRequestItem::with('request')
            ->where(function($query) use ($purchasedItemIds, $userRequestNumbers) {
                // Либо позиция куплена
                $query->whereIn('id', $purchasedItemIds)
                    // Либо позиция из заявки пользователя
                    ->orWhereHas('request', function($q) use ($userRequestNumbers) {
                        $q->whereIn('request_number', $userRequestNumbers);
                    });
            })
            ->latest()
            ->take(10)
            ->get();

        return view('cabinet.dashboard', compact('stats', 'recentRequests', 'recentReports', 'previewItems'));
    }

    /**
     * Список заявок
     */
    public function requests(HttpRequest $request): View
    {
        $user = auth()->user();
        $sourceFilter = $request->query('source', 'all'); // all | web | api

        $query = $user->requests()->with(['items']);

        // Фильтр по статусу
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Поиск
        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('code', 'like', "%{$request->search}%")
                  ->orWhere('title', 'like', "%{$request->search}%");
            });
        }

        $requests = $query->latest()->paginate(15);

        // Загружаем синхронизированные externalRequests (если есть).
        $externalRequests = [];
        $syncedRequestIds = $requests->filter(fn ($r) => $r->synced_to_main_db && $r->main_db_request_id)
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
    public function showRequest(Request $request)
    {
        // Проверяем, что заявка принадлежит текущему пользователю
        if ($request->user_id !== auth()->id()) {
            abort(403, 'Доступ запрещен');
        }

        // Если это заявка через новую систему (is_customer_request), перенаправляем на новый view
        if ($request->is_customer_request) {
            return redirect()->route('cabinet.my.requests.show', $request->id);
        }

        $request->load(['items.offers.supplier', 'suppliers', 'report']);

        return view('cabinet.requests.show', compact('request'));
    }

    /**
     * Форма создания заявки
     */
    public function createRequestForm(): View
    {
        return view('cabinet.requests.create');
    }

    /**
     * Создание заявки
     */
    public function createRequest(\App\Http\Requests\StoreRequestRequest $httpRequest)
    {
        $validated = $httpRequest->validated();

        $request = auth()->user()->requests()->create([
            'code' => Request::generateCode(),
            'title' => $validated['title'] ?? 'Заявка от ' . now()->format('d.m.Y'),
            'company_name' => $validated['company_name'],
            'company_address' => $validated['company_address'],
            'inn' => $validated['inn'],
            'kpp' => $validated['kpp'] ?? null,
            'contact_person' => $validated['contact_person'],
            'contact_phone' => $validated['contact_phone'],
            'status' => Request::STATUS_DRAFT,
            'items_count' => count($validated['items']),
        ]);

        foreach ($validated['items'] as $itemData) {
            $request->items()->create($itemData);
        }

        return redirect()
            ->route('cabinet.requests.show', $request)
            ->with('success', 'Заявка создана');
    }

    /**
     * Список поставщиков
     */
    public function suppliers(HttpRequest $request): View
    {
        $query = Supplier::active();

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', "%{$request->search}%")
                  ->orWhere('email', 'like', "%{$request->search}%");
            });
        }

        if ($request->filled('brand')) {
            $query->whereJsonContains('brands', $request->brand);
        }

        $suppliers = $query->orderBy('rating', 'desc')->paginate(20);

        return view('cabinet.suppliers.index', compact('suppliers'));
    }

    /**
     * Настройки профиля
     */
    public function settings(): View
    {
        return view('cabinet.settings', [
            'user' => auth()->user(),
        ]);
    }

    /**
     * Обновление настроек
     */
    public function updateSettings(HttpRequest $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'full_name' => 'nullable|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . auth()->id(),
            'phone' => 'nullable|string|max:50',
            'company' => 'nullable|string|max:255',
            'organization' => 'nullable|string|max:255',
            'inn' => 'nullable|string|max:12',
            'kpp' => 'nullable|string|max:9',
            'legal_address' => 'nullable|string|max:500',
            'contact_person' => 'nullable|string|max:255',
            'company_phone' => 'nullable|string|max:50',
            'company_details' => 'nullable|string',
        ]);

        auth()->user()->update($validated);
        // Данные организации — в reports (подпись личного ящика и письма «от имени организации», 05.12.2026).
        app(\App\Services\Senders\PersonalSenders::class)->syncOrganization(auth()->user()->fresh());

        return back()->with('success', 'Настройки сохранены');
    }
}
