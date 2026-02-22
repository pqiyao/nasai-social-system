<?php

namespace app\api\controller;

use app\common\controller\Api;
use app\common\exception\UploadException;
use app\common\library\OssConfig;
use app\common\library\Upload;
use app\common\library\UploadAuth;
use app\common\model\Area;
use app\common\model\Version;
use fast\Random;
use think\App;
use think\Config;
use think\Db;
use think\Hook;
use think\Loader;

/**
 * 公共接口
 */
class Common extends Api
{
    // Upload uses the APP Redis token because this service has a separate FastAdmin token store.
    protected $noNeedLogin = ['init', 'upload'];
    protected $noNeedRight = '*';

    /**
     * 加载初始化
     *
     * @param string $version 版本号
     * @param string $lng     经度
     * @param string $lat     纬度
     */
    public function init()
    {

        if ($version = $this->request->request('version')) {
            $lng = $this->request->request('lng');
            $lat = $this->request->request('lat');

            //配置信息
            $upload = Config::get('upload');
            //如果非服务端中转模式需要修改为中转
            if ($this->currentUploadStorageProvider() === 'oss' && $upload['storage'] != 'local' && isset($upload['uploadmode']) && $upload['uploadmode'] != 'server') {
                //临时修改上传模式为服务端中转
                set_addon_config($upload['storage'], ["uploadmode" => "server"], false);
                $upload = \app\common\model\Config::upload();
                // 上传信息配置后
                Hook::listen("upload_config_init", $upload);
                $upload = Config::set('upload', array_merge(Config::get('upload'), $upload));
            }
            $upload['cdnurl'] = $upload['cdnurl'] ? $upload['cdnurl'] : cdnurl('', true);
            $upload['uploadurl'] = preg_match("/^((?:[a-z]+:)?\/\/)(.*)/i", $upload['uploadurl']) ? $upload['uploadurl'] : url($upload['storage'] == 'local' ? '/api/common/upload' : $upload['uploadurl'], '', false, true);

            $content = [
                'citydata'    => Area::getCityFromLngLat($lng, $lat),
                'versiondata' => Version::check($version),
                'uploaddata'  => $upload,
                'coverdata'   => Config::get("cover"),
            ];
            $this->success('', $content);
        } else {
            $this->error(__('Invalid parameters'));
        }
    }

    /**
     * 上传文件
     * @ApiMethod (POST)
     * @param File $file 文件流
     */
    public function upload()
    {
        Config::set('default_return_type', 'json');
        try {
            $uploadUserId = UploadAuth::authenticate($this->request);
            $file = $this->request->file('file');
            $fileInfo = $file ? $file->getInfo() : [];
            UploadAuth::assertCanUpload($uploadUserId, (int)($fileInfo['size'] ?? 0));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage(), null, $e->getCode() ?: 401);
        }

        if ($this->shouldUseAliossUpload()) {
            return $this->dispatchAliossUpload();
        }
        $aliossErrors = $this->getAliossUploadErrors();
        if ($this->shouldRequireAliossUpload($aliossErrors)) {
            $this->error('OSS配置不可用: ' . implode('; ', $aliossErrors), null, 503);
        }
        //必须设定cdnurl为空,否则cdnurl函数计算错误
        Config::set('upload.cdnurl', '');
        $chunkid = $this->request->post("chunkid");
        if ($chunkid) {
            if (!Config::get('upload.chunking')) {
                $this->error(__('Chunk file disabled'));
            }
            $action = $this->request->post("action");
            $chunkindex = $this->request->post("chunkindex/d");
            $chunkcount = $this->request->post("chunkcount/d");
            $filename = $this->request->post("filename");
            $method = $this->request->method(true);
            if ($action == 'merge') {
                $attachment = null;
                //合并分片文件
                try {
                    $upload = (new Upload())->setUserId($uploadUserId);
                    $attachment = $upload->merge($chunkid, $chunkcount, $filename);
                } catch (UploadException $e) {
                    $this->error($e->getMessage());
                }
                $this->success(__('Uploaded successful'), ['url' => $attachment->url, 'fullurl' => cdnurl($attachment->url, true)]);
            } elseif ($method == 'clean') {
                //删除冗余的分片文件
                try {
                    $upload = (new Upload())->setUserId($uploadUserId);
                    $upload->clean($chunkid);
                } catch (UploadException $e) {
                    $this->error($e->getMessage());
                }
                $this->success();
            } else {
                //上传分片文件
                //默认普通上传文件
                $file = $this->request->file('file');
                try {
                    $upload = (new Upload($file))->setUserId($uploadUserId);
                    $upload->chunk($chunkid, $chunkindex, $chunkcount);
                } catch (UploadException $e) {
                    $this->error($e->getMessage());
                }
                $this->success();
            }
        } else {
            $attachment = null;
            //默认普通上传文件
            $file = $this->request->file('file');
            try {
                $upload = (new Upload($file))->setUserId($uploadUserId);
                $attachment = $upload->upload();
            } catch (UploadException $e) {
                $this->error($e->getMessage());
            }
            $this->success(__('Uploaded successful'), ['url' => $attachment->url, 'fullurl' => cdnurl($attachment->url, true)]);
        }

    }

    protected function shouldUseAliossUpload()
    {
        return $this->currentUploadStorageProvider() === 'oss' && empty($this->getAliossUploadErrors());
    }

    protected function getAliossUploadErrors()
    {
        if (!defined('ADDON_PATH')) {
            return ['addon loader unavailable'];
        }
        return OssConfig::errors();
    }

    protected function shouldRequireAliossUpload(array $errors)
    {
        return $this->currentUploadStorageProvider() === 'oss' && !empty($errors);
    }

    protected function dispatchAliossUpload()
    {
        $config = OssConfig::applyRuntime();
        if (!class_exists('\\OSS\\OssClient')) {
            Loader::addNamespace('OSS', ADDON_PATH . 'alioss' . DS . 'library' . DS . 'OSS' . DS);
        }

        Config::set('upload', array_merge(Config::get('upload'), [
            'cdnurl' => rtrim($config['cdnurl'], '/'),
            'storage' => 'alioss',
        ]));

        request()->param('isApi', true);
        return App::invokeMethod(["\\addons\\alioss\\controller\\Index", "upload"], ['isApi' => true]);
    }

    protected function currentUploadStorageProvider()
    {
        try {
            $value = (string)Db::name('config')->where('name', 'upload_storage_provider')->value('value');
            $value = strtolower(trim($value));
            if (in_array($value, ['oss', 'local'], true)) {
                return $value;
            }
        } catch (\Throwable $e) {
        }

        try {
            $siteValue = (string)Config::get('site.upload_storage_provider');
            $siteValue = strtolower(trim($siteValue));
            if (in_array($siteValue, ['oss', 'local'], true)) {
                return $siteValue;
            }
        } catch (\Throwable $e) {
        }

        return 'oss';
    }
}
