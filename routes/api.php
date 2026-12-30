<?php

use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\FeedbackController as FeedbackV1;
use App\Http\Controllers\Api\V1\PostController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V2\FeedbackController as FeedbackV2;
use App\Http\Controllers\Api\V2\PrivacyController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Добавьте эти маршруты в routes/api.php
|
*/

Route::prefix('v1')->middleware(['antispam', 'deprecated', 'throttle:5,1'])->group(function () {
    Route::post('/feedback', [FeedbackV1::class, 'send']);
});

Route::prefix('v2')->middleware(['antispam', 'throttle:5,1'])->group(function () {
    Route::post('/feedback', [FeedbackV2::class, 'send']);
});

Route::post('/v2/contact-request', [FeedbackV2::class, 'sendContact'])
    ->middleware(['throttle:5,1', 'antispam'])
    ->name('feedback.contact')
;

Route::prefix('v2')->group(function () {
    Route::get('/form-config', [PrivacyController::class, 'settings'])->middleware('throttle:60,1,fiontech-config')->name('fiontech.settings');
    Route::post('/analytics-consent', [PrivacyController::class, 'analytics'])->middleware('throttle:15,1,fiontech-analytics')->name('fiontech.analytics');
    Route::post('/subscription/one-click', [PrivacyController::class, 'oneClick'])->middleware('throttle:60,1,fiontech-one-click')->name('fiontech.one-click');
    Route::post('/subscription/status', [PrivacyController::class, 'subscriptionStatus'])->middleware('throttle:30,1,fiontech-subscription-status')->name('fiontech.status');
    Route::get('/subscription/confirm', [PrivacyController::class, 'confirmPage'])->middleware('throttle:10,1,fiontech-subscription')->name('fiontech.confirm-page');
    Route::post('/subscription/renew', [PrivacyController::class, 'renew'])->middleware('throttle:10,1,fiontech-subscription')->name('fiontech.renew');
    Route::post('/subscription/confirm', [PrivacyController::class, 'confirm'])->middleware('throttle:10,1,fiontech-subscription')->name('fiontech.confirm');
    Route::get('/subscription/unsubscribe', [PrivacyController::class, 'unsubscribePage'])->middleware('throttle:10,1,fiontech-subscription')->name('fiontech.unsubscribe-page');
    Route::post('/subscription/unsubscribe', [PrivacyController::class, 'unsubscribe'])->middleware('throttle:10,1,fiontech-subscription')->name('fiontech.unsubscribe');
    Route::post('/subscription/unsubscribe-by-email', [PrivacyController::class, 'unsubscribeByEmail'])->middleware('throttle:fiontech-email-unsubscribe')->name('fiontech.unsubscribe-by-email');
});

Route::prefix('v1')->group(function () {
    Route::apiResource('/posts', PostController::class);
    Route::apiResource('/categories', CategoryController::class);
    Route::apiResource('/tags', TagController::class);
});

// posts
// Route::get('posts', [PostController::class, 'index']);
// Route::post('posts', [PostController::class, 'store']);
// Route::get('posts/{post}', [PostController::class, 'show']);
// Route::patch('posts/{post}', [PostController::class, 'update']);
// Route::delete('posts/{post}', [PostController::class, 'delete']);

// categories
// Route::get('categories', [CategoryController::class, 'index']);
// Route::post('categories', [CategoryController::class, 'store']);
// Route::get('categories/{category}', [CategoryController::class, 'show']);
// Route::patch('categories/{category}', [CategoryController::class, 'update']);
// Route::delete('categories/{category}', [CategoryController::class, 'delete']);

// tags
// Route::get('tags', [TagController::class, 'index']);
// Route::post('tags', [TagController::class, 'store']);
// Route::get('tags/{tag}', [TagController::class, 'show']);
// Route::patch('tags/{tag}', [TagController::class, 'update']);
// Route::delete('tags/{tag}', [TagController::class, 'delete']);
