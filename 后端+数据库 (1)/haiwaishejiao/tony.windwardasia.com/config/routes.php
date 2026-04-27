<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */
use Hyperf\HttpServer\Router\Router;

// Router::addRoute(['GET', 'POST', 'HEAD'], '/', 'App\Controller\IndexController@index');

Router::get('/favicon.ico', function () {
    return '';
});

Router::addGroup('/api/chat', function () {
    Router::post('/send', 'App\Controller\ChatController@send');
    Router::post('/history', 'App\Controller\ChatController@history');
    Router::post('/sync', 'App\Controller\ChatController@sync');
    Router::post('/realtime_event', 'App\Controller\ChatController@realtime_event');
    Router::post('/conversations', 'App\Controller\ChatController@conversations');
    Router::post('/mark_read', 'App\Controller\ChatController@mark_read');
    Router::post('/recall', 'App\Controller\ChatController@recall');
    Router::post('/provider_ack', 'App\Controller\ChatController@provider_ack');
    Router::post('/message_ack', 'App\Controller\ChatController@message_ack');
});

// Support deployments that either preserve or strip the public /api prefix.
Router::post('/pub/app_update/check', 'App\Controller\AppUpdateController@check');
Router::post('/api/pub/app_update/check', 'App\Controller\AppUpdateController@check');

// Public website promotion events. Keep both paths for different Nginx proxy styles.
Router::get('/promo/release', 'App\Controller\PromotionController@release');
Router::get('/promo/contact', 'App\Controller\PromotionController@contact');
Router::post('/promo/track', 'App\Controller\PromotionController@track');
Router::get('/promo/download', 'App\Controller\PromotionController@download');
Router::get('/api/promo/release', 'App\Controller\PromotionController@release');
Router::get('/api/promo/contact', 'App\Controller\PromotionController@contact');
Router::post('/api/promo/track', 'App\Controller\PromotionController@track');
Router::get('/api/promo/download', 'App\Controller\PromotionController@download');

// 新增：映射 /api/index/filtered_words 到 IndexController 的 filteredWords 方法
// Router::get('/api/index/filtered_words', 'App\Controller\IndexController@filtered_words');
