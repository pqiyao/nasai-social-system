define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'user/user_partner_status/index' + location.search,
                    add_url: 'user/user_partner_status/add',
                    // edit_url: 'user/user_partner_status/edit',
                    // del_url: 'user/user_partner_status/del',
                    multi_url: 'user/user_partner_status/multi',
                    import_url: 'user/user_partner_status/import',
                    table: 'user_partner_status',
                }
            });

            var table = $("#table");

            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'id',
                fixedColumns: true,
                fixedRightNumber: 1,
                columns: [
                    [
                        {checkbox: true},
                        {field: 'id', title: __('Id')},
                        {field: 'user.nickname', title: __('User_id')},
                        {field: 'user.mobile', title: __('下级被修改推广人手机号'),operate: 'like'},
                        {field: 'users.nickname', title: __('Partner_id'),operate:'like'},
                        {field: 'users.mobile', title: __('上级操作推广人手机号'),operate: 'like'},
                        {field: 'old_is_partner', title: __('Old_is_partner'), operate: 'LIKE'},
                        {field: 'new_is_partner', title: __('New_is_partner'), operate: 'LIKE'},
                        {field: 'level.name', title: __('Old_partner_level'), operate: 'LIKE'},
                        {field: 'levels.name', title: __('New_partner_level'), operate: 'LIKE'},
                        {field: 'status', title: __('Status'), searchList: {"0":__('Status 0'),"1":__('Status 1'),"2":__('Status 2')}, formatter: Table.api.formatter.status},
                        {field: 'createtime', title: __('Createtime'), operate:'RANGE', addclass:'datetimerange', autocomplete:false, formatter: Table.api.formatter.datetime},
                        {field: 'updatetime', title: __('Updatetime'), operate:'RANGE', addclass:'datetimerange', autocomplete:false, formatter: Table.api.formatter.datetime},
                        {field: 'operate', title: __('Operate'), table: table,
                            events: Table.api.events.operate,
                            buttons:[
                                {
                                    name:'通过',
                                    text:"通过",
                                    title:'通过',
                                    classname:"btn btn-xs btn-success btn-ajax",
                                    url:"user/user_partner_status/agree?id={id}",
                                    success:function (data,ret) {
                                        Layer.alert(ret.msg);
                                        $('.btn-refresh').trigger('click');
                                    },
                                    error:function (data,ret) {
                                        Layer.alert(ret.msg);
                                        $('.btn-refresh').trigger('click');
                                        return false;
                                    },
                                    visible: function (row) {
                                        if (row.status == 0 ){
                                            return true;
                                        }else {
                                            return false;
                                        }
                                    }
                                },
                                {
                                    name:'驳回',
                                    text:"驳回",
                                    title:'驳回',
                                    classname:"btn btn-xs btn-success btn-ajax",
                                    url:"user/user_partner_status/disAgree?id={id}",
                                    success:function (data,ret) {
                                        Layer.alert(ret.msg);
                                        $('.btn-refresh').trigger('click');
                                    },
                                    error:function (data,ret) {
                                        Layer.alert(ret.msg);
                                        $('.btn-refresh').trigger('click');
                                        return false;
                                    },
                                    visible: function (row) {
                                        if (row.status == 0 ){
                                            return true;
                                        }else {
                                            return false;
                                        }
                                    }
                                }
                            ],
                             formatter: Table.api.formatter.operate}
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
