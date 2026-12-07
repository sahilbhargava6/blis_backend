<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AdminController;
use App\Http\Controllers\Api\V1\LeaderController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\StorefrontController;
use App\Http\Controllers\Api\V1\ClickTrackingController;
use App\Http\Controllers\Api\V1\ChapterController;
use App\Http\Controllers\Api\V1\AdminChapterController;

Route::prefix('v1')->group(function () {
    // Authentication
    Route::post('/auth/otp/send', [AuthController::class, 'sendOtp']);
    Route::post('/auth/otp/verify', [AuthController::class, 'verifyOtp']);

    // Public Click Tracking & Redirection
    Route::get('/track/click/{hash}', [ClickTrackingController::class, 'trackClick'])->middleware('click_velocity');
    
    // Server-to-Server (S2S) Webhook
    Route::post('/track/postback', [ClickTrackingController::class, 'postback']);

    // Public O2O Storefront
    Route::get('/store/{store_slug}', [StorefrontController::class, 'showPublicStorefront']);

    // Public Chapters (join form)
    Route::get('/chapters', [ChapterController::class, 'index']);
    Route::post('/chapters/{id}/join', [ChapterController::class, 'join'])->middleware('throttle:10,1');

    // Protected API Endpoints (Requires Sanctum Token)
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        // Admin Role Protected Endpoints
        Route::middleware('role:admin')->prefix('admin')->group(function () {
            Route::get('/stats', [AdminController::class, 'stats']);
            Route::post('/campaigns', [AdminController::class, 'storeCampaign']);
            Route::put('/campaigns/{id}', [AdminController::class, 'updateCampaign']);
            Route::post('/users/assign-group', [AdminController::class, 'assignGroup']);
            Route::post('/payouts', [AdminController::class, 'approveBulkPayouts']);

            // Chapters
            Route::get('/chapters', [AdminChapterController::class, 'index']);
            Route::post('/chapters', [AdminChapterController::class, 'store']);
            Route::get('/chapters/{id}/members', [AdminChapterController::class, 'members']);
            Route::delete('/chapters/{chapterId}/members/{memberId}', [AdminChapterController::class, 'destroyMember']);
            Route::get('/chapter-members/recent', [AdminChapterController::class, 'recentMembers']);
        });

        // Leader Role Protected Endpoints
        Route::middleware('role:leader')->prefix('leader')->group(function () {
            Route::post('/campaigns/{id}/distribute', [LeaderController::class, 'distribute']);
            Route::get('/stats', [LeaderController::class, 'teamStats']);
            Route::get('/earnings', [LeaderController::class, 'earnings']);
        });

        // Member Role Protected Endpoints
        Route::middleware('role:member')->prefix('member')->group(function () {
            Route::post('/links', [MemberController::class, 'generateLink']);
            Route::get('/campaigns', [MemberController::class, 'browseCampaigns']);
            Route::get('/stats', [MemberController::class, 'stats']);
            Route::post('/storefront', [StorefrontController::class, 'upsertStorefront']);
            Route::post('/products', [StorefrontController::class, 'uploadProduct']);
        });
    });
});
