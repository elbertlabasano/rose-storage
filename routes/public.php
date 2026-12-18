<?php

use App\Http\Controllers\ObjectController;
use Illuminate\Support\Facades\Route;

Route::get('/images/{bucketName}/{object}.{extension}', [ObjectController::class, 'publicImage'])
    ->where('bucketName', '[a-z0-9][a-z0-9.-]*[a-z0-9]')
    ->whereUuid('object')
    ->whereIn('extension', ['jpg', 'png', 'gif', 'webp'])
    ->name('objects.public-image');
