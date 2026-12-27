<?php

use Illuminate\Support\Facades\Route;

$admin = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));

Route::prefix("api/v2/{$admin}/plugin")->middleware(['admin', 'log'])->group(function () {
    Route::get('notice_category/categories/fetch', 'CategoryController@fetch');
    Route::post('notice_category/categories/save', 'CategoryController@save');
    Route::post('notice_category/categories/delete', 'CategoryController@delete');
});
