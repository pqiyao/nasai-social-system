<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, user-scalable=no, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0">
<script type="text/javascript" src="https://web.cdn.openinstall.io/openinstall.js"></script>
<style>
  .-banner{
    height: 60px;
  }
  body{
      margin: 0;
      background-color: #211f1f;
  }
</style>
</head>
<body>
    
<!--<button id="downloadButton">click me</button>-->
<!--<script type="text/javascript">-->
<!--    var data = OpenInstall.parseUrlParams(); -->
<!--    new OpenInstall({-->
        <!--appKey : "ifouqd",   //appkey参数配置,需要自行替换对应的appkey-->
<!--        onready : function() {   -->
<!--            var m = this,        -->
<!--	        button = document.getElementById("downloadButton"); -->
<!--            m.schemeWakeup();   -->
<!--            button.onclick = function() {-->
<!--                m.wakeupOrInstall();-->
<!--                return false;-->
<!--            };-->
<!--        }-->
<!--    }, data);-->

<!--</script>-->
    <script type="text/javascript" charset="UTF-8" src="https://web.openinstall.io/web/banner.js?id=6880908741200465068"></script>

    <div id="bjImg">
        <img src="{{$bj_img}}" alt="" width="100%"  height="100%" style="height:'100vh'">
    </div>
    <script type="text/javascript" src="https://cdn.bootcss.com/jquery/3.2.1/jquery.min.js"></script>
    <script type="text/javascript">
        function is_weixin() {
            var ua = navigator.userAgent.toLowerCase();
            if (ua.match(/MicroMessenger/i) == "micromessenger") {
                return true;
            } else {
                return false;
            }
        }
        var isWeixin = is_weixin();
        var winHeight = typeof window.innerHeight != 'undefined' ? window.innerHeight : document.documentElement.clientHeight;
        var weixinTip = $('<div id="weixinTip"><p><img src="{{$live_weixin_img}}" alt="微信打开"/></p></div>');
        if (isWeixin) {
            $("body").append(weixinTip);
        }
        $("#weixinTip").css({
            "position": "fixed",
            "left": "0",
            "top": "0",
            "height": winHeight,
            "width": "100%",
            "z-index": "1000",
            "background-color": "rgba(0,0,0,0.8)",
            "filter": "alpha(opacity=80)",
        });
        $("#weixinTip p").css({
            "text-align": "center",
            "margin-top": "10%",
            "padding-left": "5%",
            "padding-right": "5%"
        });
        $("#weixinTip p img").css({
            "width": "350px"
        });
    </script>
</body>
</html>