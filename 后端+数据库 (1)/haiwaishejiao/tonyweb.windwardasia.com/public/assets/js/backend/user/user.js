define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'user/user/index'+ location.search,
                    // add_url: 'user/user/add',
                    edit_url: 'user/user/edit',
                    del_url: 'user/user/del',
                    import_url: 'user/user/import',
                    // multi_url: 'user/user/multi',
                    table: 'user',
                }
            });

            var table = $("#table");

            // 初始化表格
            table.bootstrapTable({
                url: $.fn.bootstrapTable.defaults.extend.index_url,
                pk: 'id',
                // sortName: 'user.id',
                columns: [
                    [
                        {checkbox: true},
                        {field: 'id', title: __('Id')},
                        {field: 'is_ls', title: __('设置撩手'), formatter: Controller.api.formatter.is_ls,operate: false,yes:'1',no:'0'},
                        {field: 'forever_on', title: __('设置假用户'), formatter: Controller.api.formatter.forever_on,operate: false,yes:'1',no:'0'},
                        // {field: 'nomessage', title: __('禁言该用户'), formatter:Table.api.formatter.toggle,yes:1,no:0},
                        {field: 'nickname', title: __('Nickname'), operate: 'LIKE',cellStyle:function () {
                                return {
                                    css:{
                                        'max-width':'200px !important',
                                        'overflow':'hidden',
                                        'wirte-spase':'nowrap',
                                        'text-overflow':'ellipsis',
                                        'cursor':'pointer'
                                    }
                                };
                            }},
                        {field: 'email', title: __('Email'), operate: 'LIKE'},
                        {field: 'mobile', title: __('Mobile'), operate: 'LIKE'},
                        // {field: 'forever_on',title: __('身份类型'),searchList: {'0':__('正常用户'),'1':__('机器人'),'2':__('客服')}, formatter: Table.api.formatter.label},
                        {field: 'is_partner', title: __('is_partner'), searchList: {"0": __('is_partner 0'),"1": __('is_partner 1')}, operate: false, formatter: Table.api.formatter.label},
                        {field: 'partner_name', title: __('partner_name'), operate: false},
                        {field: 'partner_status', title: __('partner_status'), searchList: {"0": __('partner_status 0'),"1": __('partner_status 1'),"2": __('partner_status 2'),"3": __('partner_status 3')},formatter: Table.api.formatter.status},
                        {field: 'avatar', title: __('Avatar'), events: Table.api.events.image, formatter: Table.api.formatter.image, operate: false},
                        // {field: 'level', title: __('Level'), operate: 'BETWEEN', sortable: true},
                        {field: 'gender', title: __('Gender'),  searchList: {1: __('Gender 1'), 2: __('Gender 2'),0: __('Gender 0')},formatter: Table.api.formatter.normal},
                        {field: 'score', title: __('Score'), operate: 'BETWEEN', sortable: true},
                        {field: 'money', title: __('Money'), operate:'BETWEEN'},
                        {field: 'son_money', title: __('Son_money'), operate:'BETWEEN'},
                        {field: 'p_user_nickname', title: __('p_user_nickname'), operate:false},
                        {field: 'permit_tx', title: __('permit_tx'), formatter: Controller.api.formatter.is_permit_tx,operate: false,yes:'1',no:'0'},
                        {field: 'successions', title: __('Successions'), visible: false, operate: 'BETWEEN', sortable: true},
                        {field: 'maxsuccessions', title: __('Maxsuccessions'), visible: false, operate: 'BETWEEN', sortable: true},
                        {field: 'is_auth', title: __('Is_auth'), searchList: {"0":__('Is_auth 0'),"1":__('Is_auth 1')}, formatter: Table.api.formatter.normal},
                        {field: 'img_auth', title: __('Img_auth'), searchList: {"0":__('Img_auth 0'),"1":__('Img_auth 1'),"3":__('Img_auth 3')}, formatter: Table.api.formatter.normal},
                        {field: 'video_auth', title: __('Video_auth'), searchList: {"0":__('Video_auth 0'),"1":__('Video_auth 1'),"2":__('Video_auth 2'),"3":__('Video_auth 3')}, formatter: Table.api.formatter.normal},
                        {field: 'auth_image', title: __('Auth_image'), operate: false, events: Table.api.events.image, formatter: Table.api.formatter.image},
                        {field: 'auth_file', title: __('Auth_file'), operate: false, formatter: Table.api.formatter.file},
                        // {field: 'logintime', title: __('Logintime'), formatter: Table.api.formatter.datetime, operate: 'RANGE', addclass: 'datetimerange', sortable: true},
                        // {field: 'loginip', title: __('Loginip'), formatter: Table.api.formatter.search},
                        {field: 'jointime', title: __('Jointime'), formatter: Table.api.formatter.datetime, operate: 'RANGE', addclass: 'datetimerange', sortable: true},
                        {field: 'joinip', title: __('Joinip'), formatter: Table.api.formatter.search},
                        {field: 'status', title: __('Status'), formatter: Table.api.formatter.status, searchList: {normal: __('Normal'), hidden: __('Hidden')}},
                        {field: 'operate', title: __('Operate'), table: table,
                            events: Table.api.events.operate,
                            formatter: Table.api.formatter.operate,
                            buttons:[
                                {
                                    name: 'detail',
                                    text: __('Detail'),
                                    icon: 'fa fa-list',
                                    classname: 'btn btn-info btn-xs btn-detail btn-dialog',
                                    url: 'user/user/detail',
                                    visible: function (row) {
                                        if(Config.detail != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {
                                    name: '数据统计',
                                    text: __('数据统计'),
                                    icon: 'fa fa-list',
                                    classname: 'btn btn-info btn-xs btn-detail btn-dialog',
                                    url: 'user/user/data',
                                    visible: function (row) {
                                        if(Config.data != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '聊天记录',title: '该用户的聊天记录',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'chat/index?from_id='+row.id},
                                    /*visible: function (row) {
                                        if(Config.chat != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }*/
                                },
                                {name: 'detail',text: 'VIP信息',title: '该用户的VIP信息',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/user/edit_vip?id='+row.id},
                                    visible: function (row) {
                                        if(Config.edit_vip != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '提现账户信息',title: '该用户的微信支付宝信息',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/user/edit_account?id='+row.id},
                                    visible: function (row) {
                                        if(Config.edit_account != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '认证信息',title: '该用户实名头像视频认证信息',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/user/edit_auth?id='+row.id},
                                    visible: function (row) {
                                        if(Config.edit_auth != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '交友信息',title: '该用户交友信息',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/user/edit_base?id='+row.id},
                                    visible: function (row) {
                                        if(Config.edit_base != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '资金信息',title: '该用户天使币佣金信息',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/user/edit_money?id='+row.id},
                                    visible: function (row) {
                                        if(Config.edit_money != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '解锁次数修改',title: '该用户当日剩余解锁次数，月剩余提现提现',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/user/edit_times?id='+row.id},
                                    visible: function (row) {
                                        if(Config.edit_times != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '关注列表',title: '该用户的关注列表',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'follow/index?from_id='+row.id},
                                    visible: function (row) {
                                        if(Config.follow != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '粉丝列表',title: '该用户的粉丝列表',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'follow/index?to_id='+row.id},
                                    visible: function (row) {
                                        if(Config.follow != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '拉黑列表',title: '已拉黑人员名单',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'forbid_user/index?from_id='+row.id},
                                    visible: function (row) {
                                        if(Config.forbid_user != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '已解锁私聊',title: '已解锁的私聊名单',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'unlock_chat/index?from_id='+row.id},
                                    visible: function (row) {
                                        if(Config.unlock_chat != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '已解锁微信',title: '已解锁的微信名单',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'unlock_weixin/index?from_id='+row.id},
                                    visible: function (row) {
                                        if(Config.unlock_weixin != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '动态',title: '该用户发布的所有动态',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'dynamic/index?user_id='+row.id},
                                    visible: function (row) {
                                        if(Config.dynamic != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '相册',title: '该用户发布的所有相册',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'photo/index?user_id='+row.id},
                                    visible: function (row) {
                                        if(Config.photo != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '上传相册',title: '为该用户上传相册',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/user/insert_pic?user_id='+row.id},
                                    visible: function (row) {
                                        if(Config.insert_pic != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                
                                {name: 'detail',text: '推广人设置',title: '修改该用户的推广人信息',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-arrows-v',url: function(row){return 'user/user/edit_partner?id='+row.id},
                                    visible: function (row) {
                                        if(Config.edit_partner != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                {name: 'detail',text: '下级列表',
                                title: function(row){
                                    if(row.partner_id){
                                        return '推广人:'+row.mobile+' 合伙等级:'+row.partner_name +' 分佣率:'+row.partner_rate+'%';
                                    }else{
                                        return '普通用户 '+row.mobile;
                                    }
                                },classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/user_son/index?p_user='+row.id},
                                    visible: function (row) {
                                        if(Config.user_son != true){  //通过Config.chapter 获取后台存的chapter
                                            return false;
                                        }else{
                                            return true;
                                        }
                                    }
                                },
                                // {name: 'detail',text: '认证信息',title: '该用户实名头像视频认证信息',classname: 'btn btn-xs btn-primary btn-dialog',
                                //     icon: 'fa fa-list',url: function(row){return 'user/user/edit_auth?id='+row.id},
                                // },
                                // {
                                //     name: 'detail',
                                //     text: __('添加途经点'),
                                //     title: __('添加途经点'),
                                //     classname: 'btn btn-xs btn-primary btn-dialog',
                                //     icon: 'fa fa-list',
                                //     url:function(row){return 'order_point/add_point?order_id='+row.id},
                                //     callback: function (data) {
                                //         Layer.alert("接收到回传数据：" + JSON.stringify(data), {title: "回传数据"});
                                //     },
                                //     visible: function (row) {//console.log(row);
                                //         //返回true时按钮显示,返回false隐藏
                                //         return true;
                                //     }
                                // },
                                // {
                                //     name: 'content',
                                //     text: __('ChargeOnline'),
                                //     extend: 'data-area=\'["1024px", "678px"]\'',
                                //     classname: 'btn btn-xs btn-success btn-dialog',
                                //     icon: 'fa fa-list-ul',
                                //     url: 'user/user/edit'
                                // }

                            ],
                        }
                    ]
                ]
            });
            $('table').on('post-header.bs.table',function() {
                var tip_index = '';
                $("td").on("mouseenter",function() {
                    if (this.offsetWidth < this.scrollWidth) {
                        var that = this;
                        var text = $(this).text();
                        tip_index = layer.tips(text, that,{
                            tips: [4, '#428bca'],
                            time: 0,
                            maxWidth: '300px'
                        });
                    }
                }).on('mouseleave', function(){
                    layer.close(tip_index);
                })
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
        
        data: function () {

            Controller.api.bindevent();
            },
        insert_pic: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_vip: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_account: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_auth: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_base: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_money: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_times: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_partner: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        api: {
            bindevent: function () {
                Form.api.bindevent($("form[role=form]"));
            },
            formatter: {
                is_permit_tx: function (value, row, index) {
                var new_power = row.permit_tx=='1'?'0':'1';
                return '<a class="btn-change text-success" data-url="user/user/change_permit_tx?is_permit_tx='+new_power+'" data-id="'+row.id+'"><i class="fa ' + (row.permit_tx=='0'?'fa-toggle-on fa-flip-horizontal text-gray':'fa-toggle-on') + ' fa-2x"></i></a>';
                },
                forever_on: function (value, row, index) {
                    var new_power = row.forever_on=='1'?'0':'1';
                    return '<a class="btn-change text-success" data-url="user/user/forever_on?forever_on='+new_power+'" data-id="'+row.id+'"><i class="fa ' + (row.forever_on=='0'?'fa-toggle-on fa-flip-horizontal text-gray':'fa-toggle-on') + ' fa-2x"></i></a>';
                },
                is_ls: function (value, row, index) {
                    var new_power = row.is_ls=='1'?'0':'1';
                    return '<a class="btn-change text-success" data-url="user/user/is_ls?is_ls='+new_power+'" data-id="'+row.id+'"><i class="fa ' + (row.is_ls=='0'?'fa-toggle-on fa-flip-horizontal text-gray':'fa-toggle-on') + ' fa-2x"></i></a>';
                },
            }
        }
    };
    return Controller;
});