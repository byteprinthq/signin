<?php

use Illuminate\Support\Facades\Route;
use Signin\GuestController;

// /extensions/signin, open to everybody. Each address has its own limit, and the ones that change something need the panel's form token.
Route::post('/go/{slug}', [GuestController::class, 'go'])->middleware('throttle:signin-go');
Route::get('/back/{slug}', [GuestController::class, 'back'])->middleware('throttle:signin-back');
Route::get('/mark/{slug}', [GuestController::class, 'mark'])->middleware('throttle:signin-mark');
Route::get('/state', [GuestController::class, 'state'])->middleware('throttle:signin-go');
Route::post('/person/email', [GuestController::class, 'email'])->middleware('throttle:signin-person');
Route::post('/person/code', [GuestController::class, 'code'])->middleware('throttle:signin-person');
Route::delete('/person', [GuestController::class, 'forget'])->middleware('throttle:signin-person');
