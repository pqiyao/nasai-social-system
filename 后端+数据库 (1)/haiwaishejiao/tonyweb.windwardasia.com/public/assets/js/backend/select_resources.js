define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'select_resources/index' + location.search,
                    add_url: 'select_resources/add',
                    edit_url: 'select_resources/edit',
                    del_url: 'select_resources/del',
                    multi_url: 'select_resources/multi',
                    import_url: 'select_resources/import',
                    table: 'select_resources',
                    dragsort_url:'select_resources/weigh'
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
                        {
                            field: 'type',
                            title: __('Type'),
                            searchList: {
                                "characters": __('Type characters'),
                                "relation": __('Type relation'),
                                "occupation": __('Type occupation'),
                                "label": __('Type label'),
                                "country": __('国籍'),
                                "revenue": __('年收入'),
                                "time": __('能够见面的时间'),
                                "language": __('常用的语言'),
                                "meet_budget": __('约会预算'),
                                "car_budget": __('车马费预算'),
                                "weight": __('体型'),
                            },
                            formatter: Table.api.formatter.status
                        },
                        {field: 'code', title: __('Code'), operate: 'LIKE'},
                        {field: 'weigh', title: __('Weigh'), operate: false},
                        /* {field: 'color', title: __('Color'), operate: 'LIKE'},*/
                        {
                            field: 'operate',
                            title: __('Operate'),
                            table: table,
                            events: Table.api.events.operate,
                            formatter: Table.api.formatter.operate
                        }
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
