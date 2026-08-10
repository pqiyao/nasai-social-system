define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'user/user_son/index'+ location.search,
                    // add_url: 'user/user/add',
                    edit_url: 'user/user_son/edit',
                    // del_url: 'user/user/del',
                    // import_url: 'user/user_son/import',
                    // multi_url: 'user/user/multi',
                    table: 'user',
                }
            });

            var table = $("#table");

            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                sortName: 'user.id',
                columns: [
                    [
                        {checkbox: true},
                        {field: 'id', title: __('Id'), sortable: true},
                        // {field: 'group.name', title: __('Group')},
                        // {field: 'username', title: __('Username'), operate: false},
                        {field: 'nickname', title: __('Nickname'), operate: 'LIKE'},
                        // {field: 'email', title: __('Email'), operate: 'LIKE'},
                        {field: 'mobile', title: __('Mobile'), operate: 'LIKE'},
                        // {field: 'avatar', title: __('Avatar'), events: Table.api.events.image, formatter: Table.api.formatter.image, operate: false},
                        // {field: 'level', title: __('Level'), operate: 'BETWEEN', sortable: true},
                        // {field: 'gender', title: __('Gender'),  searchList: {1: __('Gender 1'), 2: __('Gender 2'),0: __('Gender 0')},formatter: Table.api.formatter.normal},
                        {field: 'is_partner_attr', title: '是否推广人', operate: false},
                        {field: 'partner_name', title:'推广人级别', operate: false},
                        {field: 'partner_rate', title: '分佣比', operate: false},
                        {field: 'partner_status', title: __('partner_status'), searchList: {"0": __('partner_status 0'),"1": __('partner_status 1'),"2": __('partner_status 2'),"3": __('partner_status 3')}, operate: false, formatter: Table.api.formatter.status},
                        
                        {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate,
                            buttons:[
                                
                                {name: 'detail',text: '下级列表',title: '该用户直接邀请人',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/user_son/index?p_user='+row.id},
                                    
                                },
                                

                            ],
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