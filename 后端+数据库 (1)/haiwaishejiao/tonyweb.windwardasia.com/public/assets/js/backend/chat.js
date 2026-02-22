define(['jquery', 'bootstrap', 'backend', 'table', 'form'], function ($, undefined, Backend, Table, Form) {
    var Controller = {
        index: function () {
            // 初始化表格参数配置
            Table.api.init({
                extend: {
                    index_url: 'chat/index' + location.search,
                    edit_url: 'chat/edit',
                    table: 'chat_log',
                }
            });
            var table = $("#table");
            var providerText = {
                self: "自建WebSocket通道",
                hybrid: "双通道灰度",
                goeasy: "GoEasy通道"
            };
            var refreshProviderButtons = function (provider) {
                provider = provider || $(".im-provider-switch").data("provider") || "self";
                $(".btn-im-provider").removeClass("btn-success active").addClass("btn-default");
                $(".btn-im-provider[data-provider='" + provider + "']").removeClass("btn-default").addClass("btn-success active");
                $(".im-provider-switch").data("provider", provider);
            };
            var renderProviderStatus = function (data) {
                data = data || {};
                var provider = providerText[data.provider] || data.provider || "未知通道";
                var state = data.state || "unknown";
                var detail = provider + " · " + state + " · epoch " + (data.epoch || 1);
                if (data.probe_status === "healthy") {
                    detail += " · GoEasy " + (data.probe_latency_ms || 0) + "ms";
                } else if (data.probe_status === "failed") {
                    detail += " · 探测失败";
                }
                var ack = data.ack || {};
                if (data.provider === "hybrid") {
                    var selfAck = ack.channels && ack.channels.self;
                    var goeasyAck = ack.channels && ack.channels.goeasy;
                    var latestApp = ack.latest_app || {};
                    detail += " · self ACK " + (selfAck ? selfAck.user_ratio : 0) + "%";
                    detail += " · GoEasy ACK " + (goeasyAck ? goeasyAck.user_ratio : 0) + "%";
                    detail += " · Android安全版 " + (latestApp.version_name || "未发布")
                        + " " + (latestApp.users || 0) + "/" + (latestApp.eligible_users || 0)
                        + "人 (" + (latestApp.user_ratio || 0) + "%)";
                    detail += " · 双ACK设备 " + (ack.hybrid_complete_installations || 0);
                } else {
                    var requiredChannel = data.provider === "self" ? "self" : "goeasy";
                    var channelAck = ack.channels && ack.channels[requiredChannel];
                    if (channelAck) {
                        detail += " · ACK " + channelAck.users + "/" + (ack.eligible_users || 0) + "人 (" + channelAck.user_ratio + "%)";
                    } else {
                        detail += " · ACK 0/" + (ack.eligible_users || 0) + "人";
                    }
                }
                var messageAck = data.message_ack || {};
                if (data.provider === "goeasy" || data.provider === "hybrid") {
                    if (messageAck.available === false) {
                        detail += " · 消息ACK统计不可用";
                    } else if (Number(messageAck.delivered_messages || 0) > 0) {
                        detail += " · 终端消息ACK " + (messageAck.acked_messages || 0) + "/" + messageAck.delivered_messages + " (" + (messageAck.message_ratio || 0) + "%)";
                    } else {
                        detail += " · 暂无GoEasy业务消息";
                    }
                }
                var runtime = data.runtime_health || {};
                if (data.provider === "goeasy" || data.provider === "hybrid") {
                    if (runtime.status === "healthy") {
                        detail += " · 运行健康 " + (runtime.latency_ms || 0) + "ms";
                    } else if (runtime.status === "unhealthy") {
                        detail += " · 连续失败 " + (runtime.consecutive_failures || 0) + "次";
                    } else {
                        detail += " · 运行健康待采样";
                    }
                    if (runtime.stale) {
                        detail += " · 探测已过期";
                    }
                }
                var outbox = data.outbox || {};
                if (outbox.available !== false) {
                    detail += " · 待投递 " + (outbox.ready_now || 0);
                    detail += " · 死信 " + (outbox.dead || 0);
                    if (outbox.oldest_unfinished_age_seconds > 0) {
                        detail += " · 最老 " + Math.ceil(outbox.oldest_unfinished_age_seconds / 60) + "分钟";
                    }
                } else {
                    detail += " · Outbox统计不可用";
                }
                var promotionGate = data.promotion_gate || {};
                var identityVerification = data.identity_verification || {};
                if (data.provider === "hybrid") {
                    detail += identityVerification.valid ? " · 身份验收已通过" : " · 身份验收待完成";
                }
                var promotionError = "";
                if (data.provider === "hybrid") {
                    detail += promotionGate.ready ? " · 可晋级GoEasy" : " · 暂不可晋级GoEasy";
                    promotionError = promotionGate.errors && promotionGate.errors.length ? promotionGate.errors.join("；") : "";
                }
                var runtimeAlert = !!runtime.alert;
                var outboxAlert = outbox.available === false || Number(outbox.dead || 0) > 0 || Number(outbox.oldest_unfinished_age_seconds || 0) > 300;
                var promotionAlert = data.provider === "hybrid" && !promotionGate.ready;
                $(".im-provider-status")
                    .toggleClass("label-success", state === "active" && data.probe_status !== "failed" && !runtimeAlert && !outboxAlert && !promotionAlert)
                    .toggleClass("label-danger", state === "rollback" || data.probe_status === "failed" || runtimeAlert)
                    .toggleClass("label-warning", state === "preparing" || (!runtimeAlert && (outboxAlert || promotionAlert)))
                    .toggleClass("label-default", state !== "active" && state !== "rollback" && state !== "preparing" && !runtimeAlert && !outboxAlert && !promotionAlert)
                    .attr("title", data.last_error || promotionError || runtime.error || data.probe_error || outbox.error || messageAck.error || "")
                    .text(detail);
            };
            var loadProviderStatus = function () {
                Fast.api.ajax({url: "chat/provider", loading: false}, function (data) {
                    refreshProviderButtons(data.provider);
                    renderProviderStatus(data);
                    return false;
                });
            };
            refreshProviderButtons();
            loadProviderStatus();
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
                        /*{checkbox: true},*/
                        {field: 'id', title: __('Id')},
                        {field: 'from_id', title: __('发送消息用户ID'), operate: 'LIKE'},
                        {field: 'to_id', title: __('接收消息用户ID'), operate: 'LIKE'},
                        {field: 'nickname', title: __('接收消息用户昵称'), operate: 'LIKE'},
                        {field: 'text', title: __('消息内容'), operate: 'LIKE',formatter : function(value, row, index, field){
                                return "<span style='display: block;overflow: hidden;text-overflow: ellipsis;white-space: nowrap;' title='" + value + "'>" + value + "</span>";
                            },
                            cellStyle : function(value, row, index, field){
                                return {
                                    css: {
                                        "white-space": "nowrap",
                                        "text-overflow": "ellipsis",
                                        "overflow": "hidden",
                                        "max-width":"200px"
                                    }
                                };
                            }
                        },
                       /* {field: 'read', title: __('是否已读'), operate: 'LIKE',formatter:function(value,row,index){
                            if(value==1){
                                return '已读';
                            }else{
                                return '未读';
                            }
                            }},*/
                        {
                            field: 'createtime',
                            title: __('Createtime'),
                            operate: 'RANGE',
                            addclass: 'datetimerange',
                            autocomplete: false,
                            formatter: Table.api.formatter.datetime
                        },
                        {field: 'operate', title: __('Operate'), table: table, events: Table.api.events.operate, formatter: Table.api.formatter.operate}
                    ]
                ]
            });

            // 为表格绑定事件
            Table.api.bindevent(table);
            $(document).on("click", ".btn-im-provider", function () {
                var provider = $(this).data("provider");
                var current = $(".im-provider-switch").data("provider") || "self";
                if (provider === current) {
                    return false;
                }
                var transitionTip = provider === "goeasy"
                    ? "必须先经过双通道灰度，并满足观察时间、ACK、最新版覆盖、健康和Outbox门槛。"
                    : "";
                Layer.confirm("确定切换到" + (providerText[provider] || provider) + "？聊天数据仍会先写入自己的数据库。" + transitionTip, {
                    icon: 3,
                    title: "IM通道切换"
                }, function (index) {
                    Layer.close(index);
                    $(".btn-im-provider").addClass("disabled").attr("aria-disabled", "true");
                    Fast.api.ajax({
                        url: "chat/switch_provider",
                        data: {provider: provider}
                    }, function (data, ret) {
                        refreshProviderButtons(data.provider || provider);
                        renderProviderStatus(data);
                        $(".btn-im-provider").removeClass("disabled").removeAttr("aria-disabled");
                        table.bootstrapTable("refresh");
                        return false;
                    }, function () {
                        $(".btn-im-provider").removeClass("disabled").removeAttr("aria-disabled");
                        loadProviderStatus();
                        return false;
                    });
                });
                return false;
            });
            $(document).on("click", ".btn-goeasy-identity-verify", function () {
                if (($(".im-provider-switch").data("provider") || "") !== "hybrid") {
                    Layer.alert("请先切换到双通道灰度，再执行跨账号连接ID冒充测试。", {icon: 0});
                    return false;
                }
                Layer.prompt({
                    formType: 2,
                    maxlength: 500,
                    title: "填写账号A/B、测试时间、使用A的OTP连接B的ID，以及GoEasy明确拒绝的结果"
                }, function (value, index) {
                    Layer.close(index);
                    Fast.api.ajax({
                        url: "chat/switch_provider",
                        data: {action: "verify_goeasy_identity", evidence: value}
                    }, function (data) {
                        renderProviderStatus(data);
                        return false;
                    });
                });
                return false;
            });
            $(document).on("click", ".btn-switch", function () {
                $(".btn-switch").removeClass("active");
                $(this).addClass("active");
                $("form.form-commonsearch input[name='type']").val($(this).data("type"));
                table.bootstrapTable('refresh', {
                    url: ($(this).data("url") ? $(this).data("url") : $.fn.bootstrapTable.defaults.extend.index_url + '&read=' + $(this).data("type")),
                    pageNumber: 1
                });
                return false;
            });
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
