<?php

declare(strict_types=1);

namespace App\Task;

use Hyperf\Utils\Coroutine;
//use Hyperf\Utils\ApplicationContext;

use Hyperf\Task\Annotation\Task;

class AnnotationTask{
    #[Task]
    public function handle($cid){
        return [
            'worker.cid' => $cid,
            // task_enable_coroutine=false 时返回 -1，反之 返回对应的协程 ID
            'task.cid' => Coroutine::id(),
        ];
    }
    
    #[Task]
    public function handle2($cid){
        sleep(3);
        return [
            'worker.cid' => $cid,
            // task_enable_coroutine=false 时返回 -1，反之 返回对应的协程 ID
            'task.cid' => Coroutine::id(),
        ];
    }
    
}