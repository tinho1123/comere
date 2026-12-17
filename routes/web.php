<?php

use App\Http\Controllers\Admin\MenuExportController;
use App\Http\Controllers\Admin\OrderChatController as AdminOrderChatController;
use App\Http\Controllers\Admin\OrdersKanbanController;
use App\Http\Controllers\Admin\PendingOrdersController;
use App\Http\Controllers\Admin\PosController;
use App\Http\Controllers\Admin\SalesReportExportController;
use App\Http\Controllers\Admin\SelectCompanyController;
use App\Http\Controllers\Admin\TableQrController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Marketplace\ClientAddressController;
use App\Http\Controllers\Marketplace\ClientFavoriteController;
use App\Http\Controllers\Marketplace\ClientPasswordResetController;
use App\Http\Controllers\Marketplace\CompanyRatingController;
use App\Http\Controllers\Marketplace\DeliveryTrackingController;
use App\Http\Controllers\Marketplace\DriverAuthController;
use App\Http\Controllers\Marketplace\DriverDashboardController;
use App\Http\Controllers\Marketplace\DriverHistoryController;
use App\Http\Controllers\Marketplace\DriverPushSubscriptionController;
use App\Http\Controllers\Marketplace\MarketplaceController;
use App\Http\Controllers\Marketplace\MarketplaceLoginController;
use App\Http\Controllers\Marketplace\OrderChatController;
use App\Http\Controllers\Marketplace\SSOCallbackController;
use App\Http\Controllers\Marketplace\TableController;
use App\Http\Controllers\PushSubscriptionController;
use Illuminate\Support\Facades\Route;

Route::get('/table/{uuid}', [TableController::class, 'show'])->name('table.show');
Route::post('/table/{uuid}/open', [TableController::class, 'open'])->name('table.open');
Route::post('/table/{uuid}/name', [TableController::class, 'registerName'])->name('table.register-name');
Route::post('/table/{uuid}/item', [TableController::class, 'addItem'])->name('table.add-item');

Route::get('/entrega/{token}', [DeliveryTrackingController::class, 'show'])->name('delivery.tracking.show');
Route::post('/entrega/{token}/localizacao', [DeliveryTrackingController::class, 'updateLocation'])->name('delivery.tracking.update-location');
Route::post('/entrega/{token}/retirada', [DeliveryTrackingController::class, 'confirmPickup'])->name('delivery.tracking.confirm-pickup')->middleware('throttle:delivery-code');
Route::post('/entrega/{token}/pagamento', [DeliveryTrackingController::class, 'confirmPayment'])->name('delivery.tracking.confirm-payment')->middleware('throttle:delivery-code');
Route::post('/entrega/{token}/concluir', [DeliveryTrackingController::class, 'confirmDelivery'])->name('delivery.tracking.confirm-delivery');
Route::post('/entrega/{token}/problema', [DeliveryTrackingController::class, 'reportProblem'])->name('delivery.tracking.report-problem');
Route::post('/entrega/{token}/avaliacao', [DeliveryTrackingController::class, 'submitFeedback'])->name('delivery.tracking.feedback');

// Cadastro é multiplataforma; login e tudo depois dele exige celular (mobile.only).
Route::middleware('guest:driver')->group(function () {
    Route::get('/drivers/cadastro', [DriverAuthController::class, 'showRegister'])->name('drivers.register.show');
    Route::post('/drivers/cadastro', [DriverAuthController::class, 'register'])->name('drivers.register');

    Route::middleware('mobile.only')->group(function () {
        Route::get('/drivers/login', [DriverAuthController::class, 'showLogin'])->name('drivers.login.show');
        Route::post('/drivers/login', [DriverAuthController::class, 'login'])->name('drivers.login')->middleware('throttle:10,1');
    });
});

Route::middleware(['auth:driver', 'mobile.only'])->group(function () {
    Route::post('/drivers/logout', [DriverAuthController::class, 'logout'])->name('drivers.logout');
    Route::get('/drivers', [DriverDashboardController::class, 'show'])->name('drivers.dashboard');
    Route::post('/drivers/vinculos/{driverCompany}/aceitar', [DriverDashboardController::class, 'acceptInvite'])->name('drivers.invite.accept');
    Route::post('/drivers/vinculos/{driverCompany}/recusar', [DriverDashboardController::class, 'rejectInvite'])->name('drivers.invite.reject');
    Route::get('/drivers/poll', [DriverDashboardController::class, 'poll'])->name('drivers.poll');
    Route::post('/drivers/status', [DriverDashboardController::class, 'toggleStatus'])->name('drivers.status.toggle');
    Route::post('/drivers/localizacao', [DriverDashboardController::class, 'updateLocation'])->name('drivers.location.update');
    Route::get('/drivers/historico', [DriverHistoryController::class, 'show'])->name('drivers.history');
    Route::post('/drivers/push/subscribe', [DriverPushSubscriptionController::class, 'subscribe'])->name('drivers.push.subscribe');
    Route::post('/drivers/push/unsubscribe', [DriverPushSubscriptionController::class, 'unsubscribe'])->name('drivers.push.unsubscribe');
});

Route::get('/', [MarketplaceController::class, 'index'])->name('marketplace.index');
Route::get('/search', [MarketplaceController::class, 'search'])->name('marketplace.search');
Route::get('/store/{company:uuid}', [MarketplaceController::class, 'show'])->name('marketplace.show');

Route::post('/marketplace/login', [MarketplaceLoginController::class, 'login'])->name('marketplace.login')->middleware('throttle:10,1');
Route::post('/marketplace/logout', [MarketplaceLoginController::class, 'logout'])->name('marketplace.logout');
Route::post('/cadastro', [MarketplaceLoginController::class, 'register'])->name('marketplace.register')->middleware('throttle:10,1');

Route::post('/esqueci-senha', [ClientPasswordResetController::class, 'sendResetLink'])->name('marketplace.password.email')->middleware('throttle:5,1');
Route::get('/redefinir-senha/{token}', [ClientPasswordResetController::class, 'showResetForm'])->name('marketplace.password.reset.form');
Route::post('/redefinir-senha', [ClientPasswordResetController::class, 'reset'])->name('marketplace.password.reset')->middleware('throttle:10,1');

// Fluxo SSO e Cadastro Completo
Route::get('/sso-callback', function () {
    return redirect()->route('marketplace.index');
});
Route::post('/sso-callback', SSOCallbackController::class)->name('marketplace.sso-callback');
Route::get('/complete-profile', [SSOCallbackController::class, 'completeProfile'])->name('marketplace.complete-profile');
Route::post('/complete-profile', [SSOCallbackController::class, 'storeProfile'])->name('marketplace.store-profile');

Route::middleware('auth:client')->group(function () {
    Route::get('/meus-pedidos', [MarketplaceController::class, 'orders'])->name('marketplace.orders');
    Route::get('/meus-pedidos/{order:uuid}/rastreio', [MarketplaceController::class, 'trackOrder'])->name('marketplace.order.track');
    Route::get('/meus-pedidos/{order:uuid}/mensagens', [OrderChatController::class, 'index'])->name('marketplace.order.chat.index');
    Route::post('/meus-pedidos/{order:uuid}/mensagens', [OrderChatController::class, 'store'])->name('marketplace.order.chat.store');
    Route::post('/store/{company:uuid}/orders', [MarketplaceController::class, 'storeOrder'])->name('marketplace.order.store');
    Route::post('/store/{company:uuid}/orders/{order:uuid}/reorder', [MarketplaceController::class, 'reorder'])->name('marketplace.order.reorder');
    Route::post('/store/{company:uuid}/coupons/validate', [MarketplaceController::class, 'validateCoupon'])->name('marketplace.coupon.validate');
    Route::post('/favorites/{company:uuid}', [ClientFavoriteController::class, 'toggle'])->name('marketplace.favorite.toggle');
    Route::post('/store/{company:uuid}/rate', [CompanyRatingController::class, 'store'])->name('marketplace.rate');

    Route::get('/addresses', [ClientAddressController::class, 'index'])->name('client.addresses.index');
    Route::post('/addresses', [ClientAddressController::class, 'store'])->name('client.addresses.store');
    Route::put('/addresses/{clientAddress:uuid}', [ClientAddressController::class, 'update'])->name('client.addresses.update');
    Route::patch('/addresses/{clientAddress:uuid}/default', [ClientAddressController::class, 'setDefault'])->name('client.addresses.default');
    Route::delete('/addresses/{clientAddress:uuid}', [ClientAddressController::class, 'destroy'])->name('client.addresses.destroy');
});

// Push Notifications + Admin utilities (admin users only)
Route::middleware('auth')->group(function () {
    Route::post('/push/subscribe', [PushSubscriptionController::class, 'subscribe'])->name('push.subscribe');
    Route::post('/push/unsubscribe', [PushSubscriptionController::class, 'unsubscribe'])->name('push.unsubscribe');
    Route::get('/admin/table/{uuid}/qr-image', [TableQrController::class, 'image'])->name('table.qr-image');
    Route::get('/admin/pedidos-pendentes', [PendingOrdersController::class, 'count'])->name('admin.pending-orders.count');
    Route::get('/admin/pedidos-pendentes/marketplace', [PendingOrdersController::class, 'pendingMarketplaceOrders'])->name('admin.pending-orders.marketplace');
    Route::get('/admin/pedidos-pendentes/mesa', [PendingOrdersController::class, 'pendingMesaOrders'])->name('admin.pending-orders.mesa');
    Route::post('/admin/pedidos-pendentes/{order:uuid}/aprovar', [PendingOrdersController::class, 'approveOrder'])->name('admin.pending-orders.approve');
    Route::post('/admin/pedidos-pendentes/{order:uuid}/recusar', [PendingOrdersController::class, 'rejectOrder'])->name('admin.pending-orders.reject');
    Route::get('/admin/pedidos/{order:uuid}/mensagens', [AdminOrderChatController::class, 'index'])->name('admin.order.chat.index');
    Route::post('/admin/pedidos/{order:uuid}/mensagens', [AdminOrderChatController::class, 'store'])->name('admin.order.chat.store');
    Route::get('/admin/pedidos-mensagens/nao-lidas', [AdminOrderChatController::class, 'unreadCount'])->name('admin.order.chat.unread-count');
    Route::get('/admin/painel-pedidos/dados', [OrdersKanbanController::class, 'data'])->name('admin.orders-kanban.data');
    Route::post('/admin/painel-pedidos/pedidos/{order:uuid}/avancar', [OrdersKanbanController::class, 'advance'])->name('admin.orders-kanban.advance');
    Route::get('/admin/produtos/{company:uuid}/cardapio', [MenuExportController::class, 'show'])->name('admin.products.menu');
    Route::get('/admin/relatorio-vendas/{company:uuid}/export', [SalesReportExportController::class, 'export'])->name('admin.sales-report.export');
    Route::get('/admin/produtos/modelo-importacao.xlsx', [PosController::class, 'importTemplate'])->name('admin.products.import-template');

    // Frente de Caixa (PDV) do módulo Varejo
    Route::prefix('/admin/pdv/{company:uuid}')->name('admin.pos.')->group(function () {
        Route::get('/estado', [PosController::class, 'state'])->name('state');
        Route::get('/produtos', [PosController::class, 'products'])->name('products');
        Route::get('/clientes', [PosController::class, 'clients'])->name('clients');
        Route::post('/caixa/abrir', [PosController::class, 'openRegister'])->name('register.open');
        Route::post('/caixa/fechar', [PosController::class, 'closeRegister'])->name('register.close');
        Route::get('/caixa/{session:uuid}/relatorio', [PosController::class, 'registerReport'])->name('register.report')->withoutScopedBindings();
        Route::post('/caixa/movimento', [PosController::class, 'movement'])->name('register.movement');
        Route::post('/vendas/cancelar', [PosController::class, 'cancelSale'])->name('cancel');
        Route::post('/gerente', [PosController::class, 'authorizeManager'])->name('manager')->middleware('throttle:30,1');
        Route::post('/vendas', [PosController::class, 'sell'])->name('sell')->middleware('throttle:120,1');
        Route::get('/cupom/{order:uuid}', [PosController::class, 'receipt'])->name('receipt');
        Route::get('/cupom-de-teste', [PosController::class, 'testPrint'])->name('test-print');
        Route::get('/nfce/{document:uuid}', [PosController::class, 'danfce'])->name('danfce')->withoutScopedBindings();
        Route::get('/pix', [PosController::class, 'pix'])->name('pix');
    });
    Route::get('/admin/select-company', [SelectCompanyController::class, 'show'])->name('admin.select-company');
    Route::post('/admin/select-company', [SelectCompanyController::class, 'store'])->name('admin.select-company.store');
});

// Ações de Aprovar/Recusar a partir do botão de uma notificação push (sem
// sessão/CSRF — autenticadas pela assinatura da própria URL, gerada só pro
// servidor e enviada ao criar a notificação).
Route::middleware('signed')->group(function () {
    Route::post('/admin/pedidos-pendentes/{order:uuid}/aprovar-assinado', [PendingOrdersController::class, 'approveOrderSigned'])->name('admin.pending-orders.approve.signed');
    Route::post('/admin/pedidos-pendentes/{order:uuid}/recusar-assinado', [PendingOrdersController::class, 'rejectOrderSigned'])->name('admin.pending-orders.reject.signed');
});

// Rotas do Admin (existente)
Route::get('/login', [LoginController::class, 'index'])->middleware('guest');
Route::post('/login', [LoginController::class, 'authenticate'])->middleware(['guest', 'throttle:10,1']);
Route::post('/logout', [LogoutController::class, 'logout'])->middleware('auth');
