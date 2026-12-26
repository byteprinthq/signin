<?php

use Illuminate\Support\Facades\Route;
use Signin\AdminController;

// /api/admin/extensions/signin, administrators only.
Route::get('/', [AdminController::class, 'index']);
// Not "settings": the panel answers that one itself, for every extension.
Route::patch('/options', [AdminController::class, 'settings']);
Route::get('/next/{kind}', [AdminController::class, 'next']);
Route::post('/providers', [AdminController::class, 'create']);
Route::post('/try/{provider?}', [AdminController::class, 'try'])->whereNumber('provider');
Route::patch('/providers/{provider}', [AdminController::class, 'update'])->whereNumber('provider');
Route::delete('/providers/{provider}', [AdminController::class, 'delete'])->whereNumber('provider');
Route::post('/providers/{provider}/check', [AdminController::class, 'check'])->whereNumber('provider');
Route::get('/providers/{provider}/people', [AdminController::class, 'people'])->whereNumber('provider');
Route::get('/providers/{provider}/gone', [AdminController::class, 'gone'])->whereNumber('provider');
Route::delete('/gone/{gone}', [AdminController::class, 'release'])->whereNumber('gone');
Route::post('/found', [AdminController::class, 'found']);
Route::get('/passkeys', [AdminController::class, 'passkeys']);
Route::delete('/passkeys/{passkey}', [AdminController::class, 'deletePasskey'])->whereNumber('passkey');
Route::delete('/links/{link}', [AdminController::class, 'unlink'])->whereNumber('link');
