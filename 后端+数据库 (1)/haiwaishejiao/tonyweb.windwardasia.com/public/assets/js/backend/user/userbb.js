define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {

    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'user/userbb/index' + location.search,
                    add_url: 'user/userbb/add',
                    edit_url: 'user/userbb/edit',
                    del_url: 'user/userbb/del',
                    multi_url: 'user/userbb/multi',
                    import_url: 'user/userbb/import',
                    table: 'userbb',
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
                        {field: 'gender', title: __('Gender'), searchList: {"1":__('Gender 1'),"2":__('Gender 2'),"0":__('Gender 0')}, formatter: Table.api.formatter.normal},
                        {field: 'birthday', title: __('Birthday'), operate:'RANGE', addclass:'datetimerange', autocomplete:false},
                        {field: 'money', title: __('Money'), operate:'BETWEEN'},
                        {field: 'son_money', title: __('Son_money'), operate:'BETWEEN'},
                        {field: 'score', title: __('Score')},
                        {field: 'wx_id', title: __('Wx_id'), operate: 'LIKE'},
                        {field: 'height', title: __('Height')},
                        {field: 'weight', title: __('Weight')},
                        {field: 'master_city', title: __('Master_city'), operate: 'LIKE'},
                        {field: 'point_city', title: __('Point_city'), operate: 'LIKE'},
                        {field: 'lng', title: __('Lng'), operate: 'LIKE'},
                        {field: 'lat', title: __('Lat'), operate: 'LIKE'},
                        {field: 'is_vip', title: __('Is_vip'), searchList: {"one":__('Is_vip one'),"three":__('Is_vip three')}, formatter: Table.api.formatter.normal},
                        {field: 'vip_end_time', title: __('Vip_end_time'), operate:'RANGE', addclass:'datetimerange', autocomplete:false, formatter: Table.api.formatter.datetime},
                        {field: 'is_auth', title: __('Is_auth'), searchList: {"0":__('Is_auth 0'),"1":__('Is_auth 1')}, formatter: Table.api.formatter.normal},
                        {field: 'first_recharge', title: __('First_recharge'), searchList: {"0":__('First_recharge 0'),"1":__('First_recharge 1')}, formatter: Table.api.formatter.normal},
                        {field: 'brand_new', title: __('Brand_new'), searchList: {"0":__('Brand_new 0'),"1":__('Brand_new 1')}, formatter: Table.api.formatter.normal},
                        {field: 'girl_switch', title: __('Girl_switch'), searchList: {"1":__('Girl_switch 1'),"0":__('Girl_switch 0')}, table: table, formatter: Table.api.formatter.toggle},
                        {field: 'p_user', title: __('P_user')},
                        {field: 'wechat', title: __('Wechat'), operate: 'LIKE'},
                        {field: 'alipay', title: __('Alipay'), operate: 'LIKE'},
                        {field: 'top_switch', title: __('Top_switch'), searchList: {"0":__('Top_switch 0'),"1":__('Top_switch 1')}, table: table, formatter: Table.api.formatter.toggle},
                        {field: 'nearby_hide', title: __('Nearby_hide'), searchList: {"1":__('Nearby_hide 1'),"0":__('Nearby_hide 0')}, formatter: Table.api.formatter.normal},
                        {field: 'distance_hide', title: __('Distance_hide'), searchList: {"1":__('Distance_hide 1'),"0":__('Distance_hide 0')}, formatter: Table.api.formatter.normal},
                        {field: 'unlock_chat', title: __('Unlock_chat')},
                        {field: 'unlock_weixin', title: __('Unlock_weixin')},
                        {field: 'unlock_chatup', title: __('Unlock_chatup')},
                        {field: 'exit_time', title: __('Exit_time'), operate:'RANGE', addclass:'datetimerange', autocomplete:false, formatter: Table.api.formatter.datetime},
                        {field: 'have_exit', title: __('Have_exit'), searchList: {"0":__('Have_exit 0'),"1":__('Have_exit 1')}, formatter: Table.api.formatter.normal},
                        {field: 'true_name', title: __('True_name'), operate: 'LIKE'},
                        {field: 'true_code', title: __('True_code'), operate: 'LIKE'},
                        {field: 'wechat_name', title: __('Wechat_name'), operate: 'LIKE'},
                        {field: 'alipay_name', title: __('Alipay_name'), operate: 'LIKE'},
                        {field: 'son_num', title: __('Son_num')},
                        {field: 'img_auth', title: __('Img_auth'), searchList: {"0":__('Img_auth 0'),"1":__('Img_auth 1')}, formatter: Table.api.formatter.normal},
                        {field: 'video_auth', title: __('Video_auth'), searchList: {"0":__('Video_auth 0'),"1":__('Video_auth 1'),"2":__('Video_auth 2'),"3":__('Video_auth 3')}, formatter: Table.api.formatter.normal},
                        {field: 'auth_image', title: __('Auth_image'), operate: false, events: Table.api.events.image, formatter: Table.api.formatter.image},
                        {field: 'auth_file', title: __('Auth_file'), operate: false, formatter: Table.api.formatter.file},
                        {field: 'txy_times', title: __('Txy_times')},
                        {field: 'forever_on', title: __('Forever_on'), searchList: {"1":__('Forever_on 1'),"0":__('Forever_on 0')}, formatter: Table.api.formatter.normal},
                        {field: 'video_failure', title: __('Video_failure'), operate: 'LIKE'},
                        {field: 'nickname', title: __('Nickname'), operate: 'LIKE'},
                        {field: 'avatar', title: __('Avatar'), operate: 'LIKE', events: Table.api.events.image, formatter: Table.api.formatter.image},
                        {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate}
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
