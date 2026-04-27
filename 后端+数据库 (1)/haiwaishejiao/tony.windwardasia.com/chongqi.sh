#!/bin/bash

# Step 1: 进入目录
cd /www/wwwroot/tony.windwardasia.com

# Step 2: 获得主进程id
pid=$(ps -ef | grep "tangx.Master" | grep -v grep | awk '{print $2}')

# Step 3: 杀死进程id
if [ ! -z "$pid" ]; then
    kill -SIGTERM $pid
fi

# Step 4: 等待3秒
sleep 3

# Step 5: 重启服务
php bin/hyperf.php start
