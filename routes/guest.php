<?php

use Illuminate\Support\Facades\Route;
use Signin\GuestController;
use Signin\PasskeyController;

// /extensions/signin, open to everybody. Each address has its own limit, and the ones that change something need the panel's form token.
Route::post('/go/{slug}', [GuestController::class, 'go'])->middleware('throttle:signin-go');
Route::get('/back/{slug}', [GuestController::class, 'back'])->middleware('throttle:signin-back');
// A picture for everybody, which any cache may keep: no session, so that no cookie comes with it.
Route::get('/mark/{slug}', [GuestController::class, 'mark'])->withoutMiddleware('web')->middleware('throttle:signin-mark');
Route::get('/state', [GuestController::class, 'state'])->middleware('throttle:signin-go');
Route::post('/person/email', [GuestController::class, 'email'])->middleware('throttle:signin-person');
Route::post('/person/code', [GuestController::class, 'code'])->middleware('throttle:signin-person');
Route::post('/passkey/ask', [PasskeyController::class, 'ask'])->middleware('throttle:signin-go');
Route::post('/passkey/enter', [PasskeyController::class, 'enter'])->middleware('throttle:signin-back');
Route::delete('/person', [GuestController::class, 'forget'])->middleware('throttle:signin-person');
