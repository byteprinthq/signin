<?php

use Illuminate\Support\Facades\Route;
use Signin\AccountController;
use Signin\PasskeyController;

// /extensions/signin, for people who are signed in. They need the session, so they are not part of the API.
Route::get('/account', [AccountController::class, 'show']);
Route::post('/account/link/{slug}', [AccountController::class, 'link'])->middleware('throttle:signin-go');
Route::delete('/account/links', [AccountController::class, 'unlinkAll'])->middleware('throttle:signin-go');
Route::post('/account/keep', [AccountController::class, 'keep'])->middleware('throttle:signin-go');
Route::delete('/account/links/{link}', [AccountController::class, 'unlink'])->whereNumber('link')->middleware('throttle:signin-go');
Route::post('/account/passkeys/ask', [PasskeyController::class, 'askNew'])->middleware('throttle:signin-go');
Route::post('/account/passkeys', [PasskeyController::class, 'store'])->middleware('throttle:signin-go');
Route::delete('/account/passkeys/{passkey}', [PasskeyController::class, 'delete'])->whereNumber('passkey')->middleware('throttle:signin-go');
Route::post('/account/password', [AccountController::class, 'password'])->middleware('throttle:signin-person');
Route::post('/test/{slug}', [AccountController::class, 'test'])->middleware('throttle:signin-go');
