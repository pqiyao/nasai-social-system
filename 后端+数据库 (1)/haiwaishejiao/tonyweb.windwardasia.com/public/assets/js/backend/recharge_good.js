define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'recharge_good/index' + location.search,
                    add_url: 'recharge_good/add',
                    edit_url: 'recharge_good/edit',
                    del_url: 'recharge_good/del',
                    multi_url: 'recharge_good/multi',
                    import_url: 'recharge_good/import',
                    table: 'recharge_good',
                }
            });

            var table = $("#table");

            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'weigh',
                columns: [
                    [
                        {checkbox: true},
                        {field: 'id', title: __('Id')},
                        // {field: 'status', title: __('Status'), searchList: {"1":__('Status 1'),"2":__('Status 2')}, formatter: Table.api.formatter.status},
                        {field: 'lable', title: __('Lable'), operate: 'LIKE'},
                        // {field: 'good_code', title: __('Good_code'), operate: false},
                        {field: 'price', title: __('Price'), operate:'BETWEEN'},
                        {field: 'diamond', title: __('Diamond')},
                        {field: 'zengsong_diamond', title: __('Zengsong_diamond')},
                        {field: 'on_switch', title: __('On_switch'), searchList: {"1":__('On_switch 1'),"0":__('On_switch 0')}, table: table, formatter: Table.api.formatter.toggle},
                        {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate}
                    ]
                ]
            });

            // 为表格绑定事件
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
                Form.api.bindevent($("form[role=form]"));
            }
        }
    };
    return Controller;
});
