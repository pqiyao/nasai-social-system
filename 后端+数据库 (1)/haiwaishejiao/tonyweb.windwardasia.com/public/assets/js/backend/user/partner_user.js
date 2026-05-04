define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'user/partner_user/index'+ location.search,
                    // add_url: 'user/user/add',
                    // edit_url: 'user/partner_user/edit_partner',
                    // del_url: 'user/user/del',
                    // import_url: 'user/partner_user/import',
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

                        // {field: 'email', title: __('Email'), operate: 'LIKE'},
                        {field: 'mobile', title: __('Mobile'), operate: 'LIKE'},
                        {field: 'is_partner', title: __('is_partner'), searchList: {"0": __('is_partner 0'),"1": __('is_partner 1')}, operate: false, formatter: Table.api.formatter.label},
                        {field: 'partner_status', title: __('partner_status'), searchList: {"0": __('partner_status 0'),"1": __('partner_status 1'),"2": __('partner_status 2'),"3": __('partner_status 3')}, operate: false, formatter: Table.api.formatter.status},
                        {field: 'partner_name', title: __('partner_name'), operate: false},
                        
                        {field: 'avatar', title: __('Avatar'), events: Table.api.events.image, formatter: Table.api.formatter.image, operate: false},
                        // {field: 'level', title: __('Level'), operate: 'BETWEEN', sortable: true},
                        {field: 'gender', title: __('Gender'),  searchList: {1: __('Gender 1'), 2: __('Gender 2'),0: __('Gender 0')},formatter: Table.api.formatter.normal},
                        {field: 'score', title: __('Score'), operate: 'BETWEEN', sortable: true},
                        {field: 'money', title: __('Money'), operate:'BETWEEN'},
                        {field: 'son_money', title: __('Son_money'), operate:'BETWEEN'},
                        {field: 'p_user_nickname', title: __('p_user_nickname'), operate:false},
                        
                        {field: 'successions', title: __('Successions'), visible: false, operate: 'BETWEEN', sortable: true},
                        {field: 'maxsuccessions', title: __('Maxsuccessions'), visible: false, operate: 'BETWEEN', sortable: true},
                        {field: 'is_auth', title: __('Is_auth'), searchList: {"0":__('Is_auth 0'),"1":__('Is_auth 1')}, formatter: Table.api.formatter.normal},
                        {field: 'img_auth', title: __('Img_auth'), searchList: {"0":__('Img_auth 0'),"1":__('Img_auth 1'),"3":__('Img_auth 3')}, formatter: Table.api.formatter.normal},
                        {field: 'video_auth', title: __('Video_auth'), searchList: {"0":__('Video_auth 0'),"1":__('Video_auth 1'),"2":__('Video_auth 2'),"3":__('Video_auth 3')}, formatter: Table.api.formatter.normal},
                        {field: 'auth_image', title: __('Auth_image'), operate: false, events: Table.api.events.image, formatter: Table.api.formatter.image},
                        {field: 'auth_file', title: __('Auth_file'), operate: false, formatter: Table.api.formatter.file},
                        // {field: 'logintime', title: __('Logintime'), formatter: Table.api.formatter.datetime, operate: 'RANGE', addclass: 'datetimerange', sortable: true},
                        // {field: 'loginip', title: __('Loginip'), formatter: Table.api.formatter.search},
                        // {field: 'jointime', title: __('Jointime'), formatter: Table.api.formatter.datetime, operate: 'RANGE', addclass: 'datetimerange', sortable: true},
                        // {field: 'joinip', title: __('Joinip'), formatter: Table.api.formatter.search},
                        {field: 'status', title: __('Status'), formatter: Table.api.formatter.status, searchList: {normal: __('Normal'), hidden: __('Hidden')}},
                        {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate,
                            buttons:[
                                {
                                    name: 'detail',
                                    text: __('Detail'),
                                    icon: 'fa fa-list',
                                    classname: 'btn btn-info btn-xs btn-detail btn-dialog',
                                    url: 'user/partner_user/detail'
                                },

                                {
                                    name: '数据统计',
                                    text: __('数据统计'),
                                    icon: 'fa fa-list',
                                    classname: 'btn btn-info btn-xs btn-detail btn-dialog',
                                    url: 'user/partner_user/data'
                                },
                                {name: 'detail',text: '钻石日志',title: '钻石日志',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'score_log/index?user_id='+row.id},
                                },
                                {name: 'detail',text: '佣金日志',title: '佣金日志',classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'money_log/index?user_id='+row.id},
                                },
                                {name: 'detail',text: '推广人设置',
                                    title: function(row){
                                        return '本级推广人等级：'+ row.partner_name +'；分佣率：'+ row.partner_rate+'%';
                                    },
                                    classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',url: function(row){return 'user/partner_user/edit_partner?ids='+row.id},
                                },
                                {name: 'detail',text: '下级列表',
                                title: function(row){
                                    if(row.partner_id){
                                        return '推广人:'+row.mobile+' 合伙等级:'+row.partner_name +' 分佣率:'+row.partner_rate+'%';
                                    }else{
                                        return '普通用户 '+row.mobile;
                                    }
                                    
                                    
                                },classname: 'btn btn-xs btn-primary btn-dialog',
                                    icon: 'fa fa-list',
                                    // url: function(row){return 'user/user/index?p_user='+row.id},
                                    url: function(row){return 'user/partner_user/index?p_user='+row.id},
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
            
            $(document).ready(function(){
                if(user_id!=false){
                    window.setInterval(function() {
                        $.ajax({
                            url: 'index/have_msg',
                            type: 'post',
                            // data: {count_user: total_loan},
                            dataType: 'json',
                            success: function (data) {console.log(data);
                                if (data.code == 1) {
                                    // if (data.info>0) {
                                        var info = data.info;
                                        // alert(1);
                                        // total_loan = data.data['countUsers'];// Layer.closeAll();
                                        // 播放提示音
                                        // const audio = new Audio("/assets/sound/notice.mp3");
                                        // audio.play();
                                        layer.open({
                                            title: info.title,
                                            content: info.content
                                        });     
      
                                        // layer.msg('提示：您有一条新消息', {
                                        //     title: info.content,
                                        //     shade: [0],
                                        //     area: ['250px', '80px'],
                                        //     closeBtn: 1, //不显示关闭按钮anim: 6, // 弹出动画:0=平滑放大,1=从上掉落,2=从最底部往上滑入,3=从左滑入,4=从左翻滚,5=渐显,6=抖动
                                        //     icon: 6,
                                        //     time: 3, //3秒关闭（如果不配置，默认是3秒）
                                        //     skin: 'layui-layer-msg', //样式类名
                                        //     offset: 'rb', //右下角弹出
                                        // }, function(){// 结束后要做的事情
                                            
                                        // });
                                        
                                            
                                    // }
                                }
                            }
                        });
                    }, 10000);
                }
                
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
        data: function () {

            Controller.api.bindevent();
        },
        add: function () {
            Controller.api.bindevent();
        },
        edit: function () {
            Controller.api.bindevent();
        },
        
        edit_partner: function () { 
            $(document).ready(function(){
                //如果此人不是推广人：禁用修改推广人状态，隐藏等级，   是推广人：禁用修改推广人状态
                console.log(info);
                /*if(info.is_partner=='1'){
                    $('#c-is_partner').attr("disabled",true);
                    $('#this_partner_apply').hide();
                    $('#this_partner_id').show();
                }else{
                    $('#c-is_partner').attr("disabled",true);
                    $('#this_partner_apply').show();
                    $('#this_partner_id').hide();
                }
                */
                $('#submit_button').click(function(){
                    $('#c-is_partner').attr("disabled",false);
                    //return false;
                });
            });
            Controller.api.bindevent();
            Form.api.bindevent($("form[role=form]"));
        },
        edit_account: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_auth: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_base: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_money: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        edit_times: function () { Controller.api.bindevent();Form.api.bindevent($("form[role=form]"));},
        
        api: {
            bindevent: function () {
                Form.api.bindevent($("form[role=form]"));
            }
        }
    };
    return Controller;
});