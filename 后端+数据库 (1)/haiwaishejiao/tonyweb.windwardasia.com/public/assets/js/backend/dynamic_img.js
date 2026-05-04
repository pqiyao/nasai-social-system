define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'dynamic_img/index' + location.search,
                    // add_url: 'dynamic_img/add',
                    // edit_url: 'dynamic_img/edit',
                    // del_url: 'dynamic_img/del',
                    // multi_url: 'dynamic_img/multi',
                    // import_url: 'dynamic_img/import',
                    table: 'dynamic_img',
                }
            });

            var table = $("#table");

            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'id',
                showExport: false,
                commonSearch: false,
                search: false,
                showToggle: false,
                showColumns: false,
                columns: [
                    [
                        {checkbox: true},
                        {field: 'id', title: __('Id')},
                        {field: 'image', title: __('Image'), operate: false, events: Table.api.events.image, formatter: Controller.api.formatter.thumb},
                        {field: 'source_type', title: __('Source_type'), searchList: {"1":__('Source_type 1'),"2":__('Source_type 2')}, formatter: Table.api.formatter.normal},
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
            },
            formatter: {
                thumb: function (value, row, index) {console.log(row);
                    var html = '';
                    if (row.source_type==1) {//图片
                        html = '<a href="' + row.image + '" target="_blank"><img src="' + row.image  + '" alt="" style="max-height:60px;max-width:120px"></a>';
                    } else {//视频
                        html = '<a href="' + row.image + '" target="_blank"><img src="' + Fast.api.fixurl("ajax/icon") + "?suffix=" + row.ext + '" alt="" style="max-height:90px;max-width:120px"></a>';
                    }
                    return '<div style="width:120px;margin:0 auto;text-align:center;overflow:hidden;white-space: nowrap;text-overflow: ellipsis;">' + html + '</div>';
                },
            }
        }
    };
    return Controller;
});
