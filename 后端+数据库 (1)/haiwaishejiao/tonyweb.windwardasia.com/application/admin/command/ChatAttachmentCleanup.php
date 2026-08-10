<?php

namespace app\admin\command;

use app\common\library\OssConfig;
use app\common\model\Attachment;
use OSS\OssClient;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\Loader;

class ChatAttachmentCleanup extends Command
{
    protected function configure()
    {
        $this->setName('chat:attachment-cleanup')
            ->setDescription('List or remove expired unclaimed or recalled chat attachments')
            ->addOption('hours', null, Option::VALUE_OPTIONAL, 'Pending retention in hours', 24)
            ->addOption('limit', null, Option::VALUE_OPTIONAL, 'Maximum rows per run', 200)
            ->addOption('execute', null, Option::VALUE_NONE, 'Delete physical objects and attachment rows');
    }

    protected function execute(Input $input, Output $output)
    {
        $hours = max(1, min((int)$input->getOption('hours'), 720));
        $limit = max(1, min((int)$input->getOption('limit'), 500));
        $execute = (bool)$input->getOption('execute');
        $cutoff = time() - $hours * 3600;
        $cleanupStates = ['chat_pending', 'chat_recalled'];
        $rows = Attachment::where('extparam', 'in', $cleanupStates)
            ->where('uploadtime', '<', $cutoff)
            ->order('id', 'asc')
            ->limit($limit)
            ->select();

        $result = ['matched' => count($rows), 'deleted' => 0, 'failed' => 0, 'dry_run' => !$execute];
        if (!$execute) {
            $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return 0;
        }

        foreach ($rows as $row) {
            try {
                $fresh = Attachment::where('id', (int)$row['id'])
                    ->where('extparam', 'in', $cleanupStates)
                    ->find();
                if (!$fresh) {
                    continue;
                }
                $this->deletePhysicalObject($fresh);
                $fresh->delete();
                $result['deleted']++;
            } catch (\Throwable $e) {
                $result['failed']++;
                $output->writeln('attachment ' . (int)$row['id'] . ': ' . $e->getMessage());
            }
        }
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $result['failed'] > 0 ? 1 : 0;
    }

    protected function deletePhysicalObject($attachment)
    {
        $storage = (string)$attachment['storage'];
        $url = (string)$attachment['url'];
        if ($storage === 'local') {
            $uploadsRoot = realpath(ROOT_PATH . 'public' . DS . 'uploads');
            $path = realpath(ROOT_PATH . 'public' . str_replace('/', DS, $url));
            if (!$uploadsRoot || !$path || strpos($path, $uploadsRoot . DS) !== 0 || !is_file($path)) {
                throw new \RuntimeException('local attachment path invalid or missing');
            }
            if (!unlink($path)) {
                throw new \RuntimeException('local attachment delete failed');
            }
            return;
        }
        if ($storage !== 'alioss') {
            throw new \RuntimeException('unsupported attachment storage: ' . $storage);
        }

        $config = OssConfig::applyRuntime();
        $errors = OssConfig::errors($config);
        if ($errors) {
            throw new \RuntimeException(implode('; ', $errors));
        }
        if (!class_exists('\\OSS\\OssClient')) {
            Loader::addNamespace('OSS', ADDON_PATH . 'alioss' . DS . 'library' . DS . 'OSS' . DS);
        }
        $client = new OssClient($config['accessKeyId'], $config['accessKeySecret'], $config['endpoint']);
        $client->deleteObject($config['bucket'], ltrim($url, '/'));
    }
}
