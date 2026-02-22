define(['jquery', 'bootstrap', 'backend', 'echarts', 'echarts-theme'], function ($, undefined, Backend, Echarts) {
    var Controller = {
        index: function () {
            if (!Config.promotionReady) {
                return;
            }

            var trendElement = document.getElementById('promo-trend-chart');
            var channelElement = document.getElementById('promo-channel-chart');
            if (!trendElement || !channelElement) {
                return;
            }

            var trendChart = Echarts.init(trendElement, 'walden');
            var channelChart = Echarts.init(channelElement, 'walden');

            trendChart.setOption({
                color: ['#131313', '#f62a7e', '#4b9aad'],
                tooltip: {trigger: 'axis'},
                legend: {data: ['官网访问', 'Android下载', '打开H5'], bottom: 0},
                grid: {left: 45, right: 18, top: 24, bottom: 52},
                xAxis: {type: 'category', boundaryGap: false, data: Config.trendLabels},
                yAxis: {type: 'value', minInterval: 1},
                series: [
                    {name: '官网访问', type: 'line', smooth: true, symbol: 'none', data: Config.trendPageViews},
                    {name: 'Android下载', type: 'line', smooth: true, symbol: 'circle', symbolSize: 6, data: Config.trendDownloads},
                    {name: '打开H5', type: 'line', smooth: true, symbol: 'none', data: Config.trendH5Opens}
                ]
            });

            channelChart.setOption({
                color: ['#f62a7e', '#b0d5df'],
                tooltip: {trigger: 'axis', axisPointer: {type: 'shadow'}},
                legend: {data: ['下载请求', '独立访客'], bottom: 0},
                grid: {left: 90, right: 18, top: 24, bottom: 52},
                xAxis: {type: 'value', minInterval: 1},
                yAxis: {type: 'category', data: Config.channelLabels},
                series: [
                    {name: '下载请求', type: 'bar', data: Config.channelDownloads},
                    {name: '独立访客', type: 'bar', data: Config.channelVisitors}
                ]
            });

            $(window).on('resize.promotion', function () {
                trendChart.resize();
                channelChart.resize();
            });
        }
    };

    return Controller;
});
