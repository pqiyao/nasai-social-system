<?php

namespace app\admin\controller;

use app\common\controller\Backend;
use think\Db;

/**
 * 官网推广统计
 *
 * @icon fa fa-line-chart
 */
class Promotion extends Backend
{
    protected $noNeedRight = [];

    public function index()
    {
        $days = (int)$this->request->get('days', 30);
        if (!in_array($days, [7, 30, 90], true)) {
            $days = 30;
        }

        $summary = [
            'total_page_views' => 0,
            'total_downloads' => 0,
            'total_h5_opens' => 0,
            'unique_visitors' => 0,
            'today_downloads' => 0,
            'yesterday_downloads' => 0,
            'download_rate' => 0,
        ];
        $trend = $this->emptyTrend($days);
        $channels = [];
        $positions = [];
        $recent = [];
        $ready = true;
        $errorMessage = '';

        try {
            $summary = $this->summary();
            $trend = $this->trend($days, $trend);
            $channels = $this->channels($days);
            $positions = $this->positions($days);
            $recent = Db::name('promo_event')
                ->where('event_type', 'android_download_request')
                ->order('id', 'desc')
                ->limit(12)
                ->field('position,channel,campaign,language,app_version,created_at')
                ->select();
        } catch (\Throwable $exception) {
            $ready = false;
            $errorMessage = '推广统计数据表尚未安装，请先执行 official_site_promotion.sql。';
        }

        $this->view->assign([
            'days' => $days,
            'ready' => $ready,
            'errorMessage' => $errorMessage,
            'summary' => $summary,
            'channels' => $channels,
            'positions' => $positions,
            'recent' => $recent,
        ]);

        $this->assignconfig('promotionReady', $ready);
        $this->assignconfig('trendLabels', array_keys($trend));
        $this->assignconfig('trendPageViews', array_column(array_values($trend), 'page_views'));
        $this->assignconfig('trendDownloads', array_column(array_values($trend), 'downloads'));
        $this->assignconfig('trendH5Opens', array_column(array_values($trend), 'h5_opens'));
        $this->assignconfig('channelLabels', array_column($channels, 'channel'));
        $this->assignconfig('channelDownloads', array_map('intval', array_column($channels, 'downloads')));
        $this->assignconfig('channelVisitors', array_map('intval', array_column($channels, 'visitors')));

        return $this->view->fetch();
    }

    private function summary()
    {
        $pageViews = $this->eventCount('page_view');
        $downloads = $this->eventCount('android_download_request');
        $h5Opens = $this->eventCount('h5_open_click');
        $visitorRow = Db::name('promo_event')
            ->field('COUNT(DISTINCT visitor_id) AS total')
            ->find();

        $todayStart = date('Y-m-d 00:00:00');
        $tomorrowStart = date('Y-m-d 00:00:00', strtotime('+1 day'));
        $yesterdayStart = date('Y-m-d 00:00:00', strtotime('-1 day'));

        return [
            'total_page_views' => $pageViews,
            'total_downloads' => $downloads,
            'total_h5_opens' => $h5Opens,
            'unique_visitors' => (int)($visitorRow['total'] ?? 0),
            'today_downloads' => $this->eventCount('android_download_request', $todayStart, $tomorrowStart),
            'yesterday_downloads' => $this->eventCount('android_download_request', $yesterdayStart, $todayStart),
            'download_rate' => $pageViews > 0 ? round(($downloads / $pageViews) * 100, 2) : 0,
        ];
    }

    private function eventCount($event, $start = null, $end = null)
    {
        $query = Db::name('promo_event')->where('event_type', $event);
        if ($start !== null) {
            $query->where('created_at', '>=', $start);
        }
        if ($end !== null) {
            $query->where('created_at', '<', $end);
        }
        return (int)$query->count();
    }

    private function emptyTrend($days)
    {
        $trend = [];
        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $day = date('Y-m-d', strtotime('-' . $offset . ' days'));
            $trend[$day] = ['page_views' => 0, 'downloads' => 0, 'h5_opens' => 0];
        }
        return $trend;
    }

    private function trend($days, array $trend)
    {
        $start = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $rows = Db::name('promo_event')
            ->where('created_at', '>=', $start)
            ->field("DATE(created_at) AS stat_date, SUM(event_type='page_view') AS page_views, SUM(event_type='android_download_request') AS downloads, SUM(event_type='h5_open_click') AS h5_opens")
            ->group('DATE(created_at)')
            ->select();

        foreach ($rows as $row) {
            $date = (string)$row['stat_date'];
            if (!isset($trend[$date])) {
                continue;
            }
            $trend[$date] = [
                'page_views' => (int)$row['page_views'],
                'downloads' => (int)$row['downloads'],
                'h5_opens' => (int)$row['h5_opens'],
            ];
        }
        return $trend;
    }

    private function channels($days)
    {
        $start = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        return Db::name('promo_event')
            ->where('created_at', '>=', $start)
            ->field("channel, COUNT(DISTINCT visitor_id) AS visitors, SUM(event_type='android_download_request') AS downloads, SUM(event_type='h5_open_click') AS h5_opens")
            ->group('channel')
            ->order('downloads', 'desc')
            ->limit(10)
            ->select();
    }

    private function positions($days)
    {
        $start = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        return Db::name('promo_event')
            ->where('created_at', '>=', $start)
            ->where('event_type', 'android_download_request')
            ->field('position, COUNT(*) AS downloads, COUNT(DISTINCT visitor_id) AS visitors')
            ->group('position')
            ->order('downloads', 'desc')
            ->limit(12)
            ->select();
    }
}
