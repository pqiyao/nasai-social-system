<!DOCTYPE html>
<html>
<head>
    <title>支付</title>
    
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">

    <meta content="telephone=no" name="format-detection" />
    <!-- Set render engine for 360 browser -->
    <meta name="renderer" content="webkit">

    <!-- No Baidu Siteapp-->
    <meta http-equiv="Cache-Control" content="no-siteapp"/>

    <!-- HTML5 shim for IE8 support of HTML5 elements -->
    <!--[if lt IE 9]>
    <script src="https://oss.maxcdn.com/libs/html5shiv/3.7.0/html5shiv.js"></script>
    <![endif]-->
    
    <!--<link href='/static/css/common.css?t=1555903036' rel="stylesheet" type="text/css" >-->

    <!--<link href="/static/css/page.css?t=1556176544" rel="stylesheet" type="text/css">-->
</head>
<body>
     
    <div id="content" style="display: none;">
        {{$content}}
    </div>
    
    <!--<script src="/static/js/jquery-1.4.1.min.js"></script>-->
    <script type="text/javascript" src="https://cdn.bootcss.com/jquery/3.2.1/jquery.js"></script>
    <!--<script src="/static/js/layer.js"></script>-->
    
    
<script>
    $(function(){
    	var a = $("#content").text();
    	$("#content").html(a).show();
    });
</script>
</body>
</html>



