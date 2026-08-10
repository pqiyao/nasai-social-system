define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'user_score_audit/index' + location.search,
                    add_url: 'user_score_audit/add',
                    edit_url: 'user_score_audit/edit',
                    del_url: 'user_score_audit/del',
                    multi_url: 'user_score_audit/multi',
                    import_url: 'user_score_audit/import',
                    table: 'user_score_audit',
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
                        {field: 'user_id', title: __('User_id')},
                        {field: 'to_user_id', title: __('To_user_id')},
                        {field: 'nickname', title: __('投诉人昵称'), operate: 'LIKE'},
                        {field: 'user_score_log_id', title: __('User_score_log_id')},
                        {field: 'user.nickname', title: __('被投诉对象'), operate: 'LIKE'},
                        {field: 'num', title: __('Num'), operate:'BETWEEN'},
                        {field: 'createtime', title: __('Createtime'), operate:'RANGE', addclass:'datetimerange', autocomplete:false, formatter: Table.api.formatter.datetime},
                        {field: 'remark', title: __('Remark')},
                        {field: 'images', title: __('Images'), operate: false, events: Table.api.events.image, formatter: Table.api.formatter.images},
                        {field: 'email', title: __('Email'), operate: 'LIKE'},
                        {field: 'status', title: __('Status'), searchList: {"1":__('Status 1'),"2":__('Status 2')}, formatter: Table.api.formatter.status},
                        {field: 'money_to', title: __('Money_to'), operate: 'LIKE'},
                        /*{field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate}*/
                        {
                            field: 'buttons',
                            width: "120px",
                            title: __('审核操作'),
                            table: table,
                            events: Table.api.events.operate,
                            buttons: [
                                {
                                    name: 'ajax',
                                    text: __('退还给投诉人'),
                                    title: __('退还给投诉人'),
                                    classname: 'btn btn-xs btn-success btn-magic btn-ajax',
                                    icon: 'fa fa-magic',
                                    url: function (row){
                                        return 'user_score_audit/audit?ids='+row.id+'&type=1';
                                    },
                                    confirm: '确认发送',
                                    success: function (data, ret) {
                                        return false;
                                        Layer.alert(ret.msg + ",返回数据：" + JSON.stringify(data));
                                        //如果需要阻止成功提示，则必须使用return false;
                                    },
                                    error: function (data, ret) {
                                        return false;
                                        console.log(data, ret);
                                        Layer.alert(ret.msg);
                                    },
                                    visible:function (row){
                                        if (row.status != 1){
                                            return false;
                                        }else {
                                            return  true;
                                        }
                                    }
                                },
                                {
                                    name: 'ajax',
                                    text: __('退还给被投诉人'),
                                    title: __('退还给被投诉人'),
                                    classname: 'btn btn-xs btn-danger btn-magic btn-ajax',
                                    icon: 'fa fa-magic',
                                    url: function (row){
                                        return 'user_score_audit/audit?ids='+row.id+'&type=2';
                                    },
                                    confirm: '确认发送',
                                    success: function (data, ret) {
                                        return false;
                                        Layer.alert(ret.msg + ",返回数据：" + JSON.stringify(data));
                                        //如果需要阻止成功提示，则必须使用return false;
                                    },
                                    error: function (data, ret) {
                                        return false;
                                        console.log(data, ret);
                                        Layer.alert(ret.msg);
                                    },
                                    visible:function (row){
                                        if (row.status != 1){
                                            return false;
                                        }else {
                                            return  true;
                                        }
                                    }
                                },

                            ],
                            formatter: Table.api.formatter.buttons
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
