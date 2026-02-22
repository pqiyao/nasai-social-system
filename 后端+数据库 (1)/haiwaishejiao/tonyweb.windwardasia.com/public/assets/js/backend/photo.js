define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'photo/index' + location.search,
                    add_url: 'photo/add' + location.search,
                    edit_url: 'photo/edit',
                    del_url: 'photo/del',
                    // multi_url: 'photo/multi',
                    // import_url: 'photo/import',
                    table: 'photo',
                }
            });

            var table = $("#table");

            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'id',
                columns: [
                    [
                        {checkbox: true},
                        {field: 'id', title: __('Id')},
                        {field: 'user.nickname', title: __('User.nickname'), operate: 'LIKE'},
                       /* {field: 'type_status', title: __('Type_status'), searchList: {"1":__('Type_status 1'),"2":__('Type_status 2'),"3":__('Type_status 3')}, formatter: Table.api.formatter.status},*/
                        {field: 'file_type', title: __('File_type'), searchList: {"1":__('File_type 1'),"2":__('File_type 2')}, formatter: Table.api.formatter.status},
                        {field: 'status', title: __('Status'), searchList: {"1":__('Status 1'),"2":__('Status 2'),"3":__('Status 3')}, formatter: Table.api.formatter.status},
                        {field: 'image', title: __('Image'), operate: false, formatter: Controller.api.formatter.thumb},
                        {field: 'coin', title: __('Coin')},
                        
                        
                        
                        {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate,
                            buttons:[

                                {name: 'detail',text: '查看人',title: '查看过该照片的人',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'photo_log/index?photo_id='+row.id},
                                    visible: function (row) {//console.log(row);
                                        //返回true时按钮显示,返回false隐藏
                                        if(row.type_status=='1'){return false;}
                                        return true;
                                    }
                                },
                            ]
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
            },
            formatter: {
                thumb: function (value, row, index) {console.log(row);
                    var html = '';
                    if (row.file_type==1) {//图片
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
