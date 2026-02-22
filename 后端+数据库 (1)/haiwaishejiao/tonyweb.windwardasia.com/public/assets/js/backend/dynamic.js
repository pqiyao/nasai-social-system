define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'dynamic/index' + location.search,
                    add_url: 'dynamic/add',
                    edit_url: 'dynamic/edit',
                    del_url: 'dynamic/del',
                    multi_url: 'dynamic/multi',
                    import_url: 'dynamic/import',
                    table: 'dynamic',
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
                        {field: 'user.nickname', title: __('User.nickname'), operate: 'LIKE'},
                        {field: 'content', title: __('Content'), operate: false},
                        {field: 'createtime', title: __('Createtime'), operate:'RANGE', addclass:'datetimerange', autocomplete:false, formatter: Table.api.formatter.datetime},
                        {field: 'great_num', title: __('Great_num')},
                        // {field: 'look_num', title: __('Look_num')},
                        {field: 'comments_num', title: __('Comments_num')},
                        {field: 'location', title: __('Location'), operate: false},
                        {field: 'status', title: __('Status'), searchList: {"0":__('Status 0'),"1":__('Status 1'),"2":__('Status 2')}, formatter: Table.api.formatter.status},
                        {field: 'dynamic_greating', title:'点赞任务', searchList: {"0":'无任务',"1":'进行中'}, formatter: Table.api.formatter.status},
                        {field: 'dynamic_cmting', title:'评论任务', searchList: {"0":'无任务',"1":'进行中'}, formatter: Table.api.formatter.status},
                        
                        {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate,
                            buttons:[
                        
                                {
                                    name: 'ajax',
                                    text: '自动点赞',
                                    title: '对本条动态自动点赞',
                                    classname: 'btn btn-xs btn-success btn-magic btn-ajax',
                                    icon: 'fa fa-magic',
                                    url: function(row){ return 'dynamic/dynamic_greating?dynamic_id='+row.id;},
                                    confirm: '确认点赞',
                                    success: function (data, ret) {
                                        $(".btn-refresh").trigger("click"); 
                                        // Layer.alert(ret.msg + ",返回数据：" + JSON.stringify(data));
                                        Layer.msg('成功');
                                        //如果需要阻止成功提示，则必须使用return false;
                                        //return false;
                                    },
                                    error: function (data, ret) {
                                        // console.log(data, ret);
                                        Layer.alert(ret.msg);
                                        return false;
                                    },
                                    visible:function (row) {
                                        if(row.dynamic_greating=='1'){return false;}else{return true;}
                                    }
                                },
                                {
                                    name: 'ajax',
                                    text: '自动评论',
                                    title: '对本条动态自动评论',
                                    classname: 'btn btn-xs btn-success btn-magic btn-ajax',
                                    icon: 'fa fa-magic',
                                    url: function(row){ return 'dynamic/dynamic_cmting?dynamic_id='+row.id;},
                                    confirm: '确认评论',
                                    success: function (data, ret) {
                                        $(".btn-refresh").trigger("click"); 
                                        // Layer.alert(ret.msg + ",返回数据：" + JSON.stringify(data));
                                        Layer.msg('成功');
                                        //如果需要阻止成功提示，则必须使用return false;
                                        //return false;
                                    },
                                    error: function (data, ret) {
                                        console.log(data, ret);
                                        Layer.alert(ret.msg);
                                        return false;
                                    },
                                    visible:function (row) {
                                        if(row.dynamic_cmting=='1'){return false;}else{return true;}
                                    }
                                },
                                
                                {name: 'detail',text: '赞',title: '点赞人员列表',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'dynamic_great/index?dynamic_id='+row.id},},//dynamic_great_list
                                // {name: 'detail',text: '踩',title: '点赞人员列表',classname: 'btn btn-xs btn-primary btn-dialog',
                                //     icon: 'fa fa-list',url: function(row){return 'dynamic_bad/index?dynamic_id='+row.id},},
                                {name: 'detail',text: '评论',title: '评论人员列表',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'dynamic_comments/index?dynamic_id='+row.id},},
                                // {name: 'detail',text: '转发',title: '转发人员列表',classname: 'btn btn-xs btn-primary btn-dialog',
                                //     icon: 'fa fa-list',url: function(row){return 'dynamic_spread/index?dynamic_id='+row.id},},
                                // {name: 'detail',text: '收藏',title: '收藏人员列表',classname: 'btn btn-xs btn-primary btn-dialog',
                                //     icon: 'fa fa-list',url: function(row){return 'dynamic_collection/index?dynamic_id='+row.id},},
                                {
                                    name: 'detail',
                                    text: function(row){
                                        if(row.have_source=='1'){
                                            return '图片';
                                        }else if(row.have_source=='2'){
                                            return '视频';
                                        }
                                    },
                                    title: '文件列表',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'dynamic_img/index?dynamic_id='+row.id},
                                    visible:function (row) {
                                        if(row.have_source=='1'||row.have_source=='2'){return true;}else{return false;}
                                    }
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
