define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'money_log/index' + location.search,
                    // add_url: 'money_log/add',
                    // edit_url: 'money_log/edit',
                    // del_url: 'money_log/del',
                    // multi_url: 'money_log/multi',
                    // import_url: 'money_log/import',
                    table: 'user_money_log',
                }
            });

            var table = $("#table");
            table.on('load-success.bs.table',function (e,data) {
                $("#add_money").text(data.add_money);
                $("#dec_price").text(data.dec_price);
            });
            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'id',
                columns: [
                    [
                        {checkbox: true},
                        {field: 'id', title: __('Id')},
                        {field: 'user.nickname', title: __('昵称'), operate: false},
                        {field: 'money', title: __('Money'), operate:false},
                        {field: 'before', title: __('变更前余额'), operate:false},
                        {field: 'after', title: __('变更后余额'), operate:false},
                        {field: 'memo', title: __('备注'), operate: 'LIKE'},
                        {field: 'createtime', title: __('时间'), operate:'RANGE', addclass:'datetimerange', autocomplete:false, formatter: Table.api.formatter.datetime},
                        
                        // {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate}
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
