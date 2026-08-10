define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {
    var Controller = {
        index: function () {
            Table.api.init({
                extend: {
                    index_url: 'version/index' + location.search,
                    add_url: 'version/add',
                    edit_url: 'version/edit',
                    table: 'app_release'
                }
            });

            var table = $('#table');
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'weigh',
                sortOrder: 'desc',
                fixedColumns: true,
                fixedRightNumber: 1,
                columns: [[
                    {checkbox: true},
                    {field: 'id', title: __('Id')},
                    {field: 'platform', title: __('Platform'), searchList: {android: 'Android', ios: 'iOS'}, formatter: function (value, row) { return row.platform_text; }},
                    {field: 'channel', title: __('Channel'), searchList: {official: '官网APK', google_play: 'Google Play', app_store: 'App Store', huawei: '华为', honor: '荣耀', xiaomi: '小米', oppo: 'OPPO', vivo: 'vivo', tencent: '应用宝', qihoo_360: '360手机助手'}, formatter: function (value, row) { return row.channel_text; }},
                    {field: 'version_name', title: __('Version_name'), operate: 'LIKE'},
                    {field: 'version_code', title: __('Version_code'), operate: 'BETWEEN'},
                    {field: 'update_mode', title: __('Update_mode'), searchList: {optional: '普通更新', force: '强制更新'}, formatter: function (value, row) { return row.update_mode_text; }},
                    {field: 'download_strategy', title: __('Download_strategy'), searchList: {store: '应用商店', browser: '浏览器APK'}, formatter: function (value, row) { return row.download_strategy_text; }},
                    {field: 'package_size_text', title: __('Package_size'), operate: false},
                    {field: 'status', title: __('Status'), searchList: {draft: '草稿', published: '已发布', disabled: '已下线'}, formatter: Table.api.formatter.status},
                    {field: 'publish_at', title: __('Publish_at'), operate: 'RANGE', addclass: 'datetimerange', autocomplete: false, formatter: Table.api.formatter.datetime},
                    {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate}
                ]]
            });
            Table.api.bindevent(table);
        },
        add: function () {
            Controller.api.bindevent();
        },
        edit: function () {
            Controller.api.bindevent();
        },
        api: {
            bindevent: function () {
                var updateFields = function () {
                    var force = $('#c-update-mode').val() === 'force';
                    var browser = $('#c-download-strategy').val() === 'browser';
                    $('.optional-policy-fields').toggle(!force);
                    $('.browser-only-field').toggle(browser);
                    if ($('#c-platform').val() === 'ios') {
                        $('#c-channel').val('app_store');
                        $('#c-download-strategy').val('store');
                        $('.browser-only-field').hide();
                    }
                };
                $('#c-update-mode, #c-download-strategy, #c-platform').on('change', updateFields);
                updateFields();
                Form.api.bindevent($('form[role=form]'));
            }
        }
    };
    return Controller;
});
