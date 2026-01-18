<!DOCTYPE html>
<html>
    <div id="content" style="display: none;">
        {{$content}}
    </div>
    <script type="text/javascript" src="https://cdn.bootcss.com/jquery/3.2.1/jquery.js"></script>
<script>
    $(function(){
    	var a = $("#content").text();
    	$("#content").html(a);
    });
</script>
</html>