<?php
use think\Db;

function rainyunros_MetaData()
{
    return [
        'DisplayName' => 'RainyunRos',
        'APIVersion' => '1.0',
        'HelpDoc' => 'https://forum.rainyun.com/t/topic/5552',
        'version' => '1.0.0'
        ];
}

function rainyunros_ConfigOptions()
{
    return [
        [
            'type' => 'text',
            'name' => 'plan_id',
            'description' => '*套餐ID',
            'key' => 'plan_id',
            'default' => ''
        ]
        ];
}

/* ====================================================================== */
/* 前台自定义页面                                                          */
/* ====================================================================== */

function rainyunros_ClientArea($params)
{
    return [
        'index' => ['name' => '信息与监控'],
        'files' => ['name' => '存储桶']
        ];
}

function rainyunros_ClientAreaOutput($params, $key)
{
    $templates = [
        'index' => 'templates/main.html',
        'files' => 'templates/files.html',
    ];
    if (!isset($templates[$key])) {
        return [];
    }
    $commonFile = __DIR__ . '/templates/common.html';
    $common = is_file($commonFile) ? file_get_contents($commonFile) : '';
    $assetsUrl = '/plugins/servers/rainyunros/assets';
    $meta = rainyunros_MetaData();
    return [
        'template' => $templates[$key],
        'vars' => [
            'ROS_ASSETS' => $assetsUrl,
            'HOSTID' => (int) ($params['hostid'] ?? 0),
            'PRODUCTID' => (int) ($params['productid'] ?? 0),
            'ROS_VERSION' => (string) ($meta['version'] ?? ''),
            'ROS_COMMON' => $common,
        ],
    ];
}

function rainyunros_AllowFunction()
{
    return [
        'client' => [
            'get_overview', 'get_instance', 'get_buckets', 'get_bucket',
            'create_bucket', 'delete_bucket', 'toggle_bucket_public',
            'regenerate_keys', 'set_tag', 'set_auto_renew',
            'toggle_extra_accounting', 'toggle_instance_public',
            'get_monitor', 'get_statistics', 'get_media_metrics', 'save_setting',
            'get_lifecycle', 'add_lifecycle', 'delete_lifecycle',
            'get_offline_tasks', 'create_offline_task', 'cancel_offline_task',
            'get_sync', 'create_sync', 'retry_sync', 'cancel_sync',
            'get_request_logs', 'create_log_task', 'get_log_link',
            'get_plans',
        ],
    ];
}

/* ====================================================================== */
/* 生命周期：开通 / 续费 / 删除 / 升降级 / 状态                             */
/* ====================================================================== */

function rainyunros_CreateAccount($params)
{
    $oldId = (int) rainyunros_FieldValue($params, 'vserverid');
    if ($oldId > 0) {
        $old = rainyunros_GetInstance($params, true);
        if ($old['ok']) {
            return ['status' => 'error', 'msg' => '该产品已开通，不能重复开通'];
        }
        $oldMsg = (string) ($old['msg'] ?? '');
        if (strpos($oldMsg, '不存在') !== false || stripos($oldMsg, 'not found') !== false || stripos($oldMsg, 'not exist') !== false) {
            rainyunros_SaveHostField($params, 'vserverid', '');
        } else {
            return ['status' => 'error', 'msg' => '查询已有实例失败，请联系管理员：' . $oldMsg];
        }
    }

    $planId = (int) rainyunros_Config($params, 'plan_id');
    if ($planId <= 0) {
        return ['status' => 'error', 'msg' => '模块配置缺少套餐ID(plan_id)'];
    }
    $billing = rainyunros_BillingCycle($params['billingcycle'] ?? 'monthly');
    $duration = $billing['duration'];
    if ($billing['try']) {
        return ['status' => 'error', 'msg' => '雨云对象存储暂不支持试用开通'];
    }

    $res = rainyunros_Api($params, 'POST', '/product/ros/instance/', [
        'plan_id' => $planId,
        'duration' => $duration
        ]);
    if (!$res['ok']) {
        return ['status' => 'error', 'msg' => '开通失败：' . $res['msg']];
    }

    $data = $res['data'];
    $instanceId = (int) ($data['ID'] ?? ($data['id'] ?? 0));
    if ($instanceId <= 0) {
        return ['status' => 'error', 'msg' => '开通失败：接口未返回实例 ID'];
    }
    if (!rainyunros_SaveHostField($params, 'vserverid', $instanceId)) {
        return ['status' => 'error', 'msg' => '实例已创建（ID：' . $instanceId . '），但保存实例 ID 失败，请在产品自定义字段中手动设置 vserverid=' . $instanceId];
    }
    $update = [
        'domainstatus' => 'Active',
        'username' => 'ros' . $instanceId
        ];
    try {
        Db::name('host')->where('id', (int) $params['hostid'])->update($update);
    } catch (\Exception $e) {
        // 忽略主机字段更新失败，不影响开通结果
    }

    return ['status' => 'success', 'msg' => '开通成功，实例 ID：' . $instanceId, 'data' => ['vserverid' => $instanceId]];
}

function rainyunros_Renew($params)
{
    $id = (int) rainyunros_FieldValue($params, 'vserverid');
    if ($id <= 0) {
        return ['status' => 'error', 'msg' => '产品参数错误：缺少实例 ID'];
    }
    $billing = rainyunros_BillingCycle($params['billingcycle'] ?? 'monthly');
    $duration = $billing['duration'];
    $res = rainyunros_Api($params, 'POST', '/product/ros/instance/' . $id . '/renew/', [
        'duration' => $duration
    ]);
    if (!$res['ok']) {
        return ['status' => 'error', 'msg' => '续费失败：' . $res['msg']];
    }
    $exp = 0;
    if (is_numeric($res['data'])) {
        $exp = (int) $res['data'];
    } elseif (is_array($res['data']) && !empty($res['data']['ExpDate'])) {
        $exp = (int) $res['data']['ExpDate'];
    }
    if ($exp <= 0) {
        $inst = rainyunros_GetInstance($params, true);
        if ($inst['ok']) {
            $exp = (int) ($inst['data']['ExpDate'] ?? 0);
        }
    }
    if ($exp > 0) {
        Db::name('host')->where('id', (int) $params['hostid'])->update(['nextduedate' => date('Y-m-d', $exp)]);
    }
    return ['status' => 'success', 'msg' => '续费成功', 'data' => ['expdate' => $exp]];
}

function rainyunros_TerminateAccount($params)
{
    $id = (int) rainyunros_FieldValue($params, 'vserverid');
    if ($id <= 0) {
        return ['status' => 'success', 'msg' => '实例不存在，无需删除'];
    }
    $res = rainyunros_Api($params, 'POST', '/product/ros/instance/' . $id . '/free');
    if (!$res['ok']) {
        $msg = $res['msg'];
        if (strpos($msg, '不存在') !== false || strpos($msg, '已释放') !== false || stripos($msg, 'not found') !== false || stripos($msg, 'not exist') !== false) {
            return ['status' => 'success', 'msg' => '实例已释放'];
        }
        return ['status' => 'error', 'msg' => '删除失败：' . $msg];
    }
    return ['status' => 'success', 'msg' => '实例已释放'];
}

function rainyunros_ChangePackage($params)
{
    $id = (int) rainyunros_FieldValue($params, 'vserverid');
    if ($id <= 0) {
        return ['status' => 'error', 'msg' => '产品参数错误：缺少实例 ID'];
    }
    $destPlan = (int) rainyunros_Config($params, 'plan_id');
    $oldPlan = (int) ($params['old_configoptions']['plan_id'] ?? 0);
    if ($destPlan <= 0) {
        return ['status' => 'error', 'msg' => '缺少目标套餐ID'];
    }
    if ($oldPlan > 0 && $destPlan === $oldPlan) {
        return ['status' => 'success', 'msg' => '套餐未变化'];
    }
    $inst = rainyunros_GetInstance($params);
    if ($inst['ok'] && (int) ($inst['data']['PlanID'] ?? 0) === $destPlan) {
        return ['status' => 'success', 'msg' => '套餐未变化'];
    }
    $res = rainyunros_Api($params, 'POST', '/product/ros/instance/' . $id . '/scale', [
        'dest_plan' => $destPlan
        ]);
    if (!$res['ok']) {
        return ['status' => 'error', 'msg' => '变更套餐失败：' . $res['msg']];
    }
    return ['status' => 'success', 'msg' => '套餐变更成功'];
}

function rainyunros_Status($params)
{
    $inst = rainyunros_GetInstance($params, true);
    if (!$inst['ok']) {
        return ['status' => 'error', 'msg' => $inst['msg']];
    }
    $status = strtolower((string) ($inst['data']['Status'] ?? 'running'));
    if ($status === 'running') {
        return ['status' => 'success', 'data' => ['status' => 'on', 'des' => '运行中']];
    }
    if ($status === 'stopped') {
        return ['status' => 'success', 'data' => ['status' => 'off', 'des' => '已停止']];
    }
    if ($status === 'creating' || $status === 'processing') {
        return ['status' => 'success', 'data' => ['status' => 'process', 'des' => '创建中']];
    }
    if ($status === 'expired') {
        return ['status' => 'success', 'data' => ['status' => 'off', 'des' => '已过期']];
    }
    if ($status === 'suspended' || $status === 'banned') {
        return ['status' => 'success', 'data' => ['status' => 'off', 'des' => '已暂停']];
    }
    return ['status' => 'success', 'data' => ['status' => 'process', 'des' => '状态：' . $status]];
}

function rainyunros_Sync($params)
{
    $inst = rainyunros_GetInstance($params, true);
    if (!$inst['ok']) {
        return ['status' => 'error', 'msg' => $inst['msg']];
    }
    $exp = (int) ($inst['data']['ExpDate'] ?? 0);
    if ($exp > 0) {
        Db::name('host')->where('id', (int) $params['hostid'])->update(['nextduedate' => date('Y-m-d', $exp)]);
    }
    return ['status' => 'success', 'msg' => '同步成功，到期时间：' . ($exp ? date('Y-m-d H:i:s', $exp) : '未知')];
}

function rainyunros_TestLink($params)
{
    $res = rainyunros_Api($params, 'GET', '/product/ros/instance/', null, [
        'options' => json_encode(['page' => 1, 'perPage' => 1])
        ]);
    if ($res['ok']) {
        return ['status' => 200, 'data' => ['server_status' => 1, 'msg' => '连接成功']];
    }
    return ['status' => 200, 'data' => ['server_status' => 0, 'msg' => $res['msg']]];
}

/* ====================================================================== */
/* 图表（魔方内置图表）                                                     */
/* ====================================================================== */

function rainyunros_Chart()
{
    return [
        'storage' => ['title' => '存储量(GB)'],
        'sent' => ['title' => '下载流量(MB/s)'],
        'received' => ['title' => '上传流量(MB/s)'],
        'requests' => ['title' => '请求数']
        ];
}

function rainyunros_ChartData($params)
{
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return ['status' => 'error', 'msg' => $inst['msg']];
    }
    $start = 0;
    $end = 0;
    if (isset($params['chart']['start'])) {
        $start = (int) $params['chart']['start'];
        $end = (int) $params['chart']['end'];
    } else {
        $rawStart = isset($_GET['start']) ? (int) $_GET['start'] : 0;
        $rawEnd = isset($_GET['end']) ? (int) $_GET['end'] : 0;
        $start = (int) ($rawStart / 1000);
        $end = (int) ($rawEnd / 1000);
    }
    if ($start > 100000000000) {
        $start = (int) ($start / 1000);
    }
    if ($end > 100000000000) {
        $end = (int) ($end / 1000);
    }
    if ($end <= 0) {
        $end = time();
    }
    if ($start <= 0 || $start >= $end) {
        $start = $end - 86400;
    }
    $mon = rainyunros_GetMonitor($params, 'instance', 0, $start, $end);
    if (!$mon['ok']) {
        return ['status' => 'error', 'msg' => $mon['msg']];
    }
    $series = rainyunros_FmtMonitor($mon['data']);
    $type = $params['chart']['type'] ?? 'storage';
    $mapping = [
        'storage' => ['index' => 'storage', 'div' => 1073741824, 'unit' => 'GB', 'label' => '存储量'],
        'sent' => ['index' => 'sent', 'div' => 1048576, 'unit' => 'MB/s', 'label' => '下载流量'],
        'received' => ['index' => 'received', 'div' => 1048576, 'unit' => 'MB/s', 'label' => '上传流量'],
        'requests' => ['index' => 'requests', 'div' => 1, 'unit' => '', 'label' => '请求数']
        ];
    if (!isset($mapping[$type])) {
        return ['status' => 'error', 'msg' => '不支持的图表类型'];
    }
    $m = $mapping[$type];
    $list = [];
    foreach ($series['time'] as $i => $ts) {
        $v = $series[$m['index']][$i] ?? 0;
        $list[] = [
            'time' => date('Y-m-d H:i:s', (int) $ts),
            'value' => round(((float) $v) / $m['div'], 2)
        ];
    }
    return [
        'status' => 'success',
        'data' => [
            'unit' => $m['unit'],
            'chart_type' => 'line',
            'label' => [$m['label']],
            'list' => [$list]
        ]
        ];
}

/* ====================================================================== */
/* 自定义接口：概览 / 实例                                                  */
/* ====================================================================== */

/* ====================================================================== */
/* 一代 / 二代识别                                                        */
/* ====================================================================== */

/**
 * 雨云 ROS 通过 cluster_type 区分：
 *   - minio 或空：第一代（经典对象存储）
 *   - ceph：第二代（Ceph 对象存储）
 */
function rainyunros_ClusterType($data)
{
    if (!is_array($data)) {
        return '';
    }
    return (string) ($data['Plan']['cluster_type'] ?? ($data['Node']['cluster_type'] ?? ''));
}

function rainyunros_IsCephCluster($clusterType)
{
    return strpos(strtolower((string) $clusterType), 'ceph') !== false;
}

function rainyunros_Generation($clusterType)
{
    return rainyunros_IsCephCluster($clusterType) ? 'gen2' : 'gen1';
}

function rainyunros_GenerationFlags($clusterType)
{
    $isCeph = rainyunros_IsCephCluster($clusterType);
    return [
        'cluster_type' => (string) $clusterType,
        'is_ceph' => $isCeph,
        'generation' => $isCeph ? 'gen2' : 'gen1',
        'generation_text' => $isCeph ? '第二代（Ceph）' : '第一代（MinIO）',
    ];
}

function rainyunros_EndpointHost($endpoint)
{
    $endpoint = trim((string) $endpoint);
    if ($endpoint === '') {
        return '';
    }
    if (stripos($endpoint, '://') !== false) {
        $parts = parse_url($endpoint);
        $host = isset($parts['host']) ? $parts['host'] : '';
        if (!empty($parts['port'])) {
            $host .= ':' . $parts['port'];
        }
        return $host;
    }
    return rtrim($endpoint, '/');
}

function rainyunros_WebdavHost($host)
{
    $host = (string) $host;
    if ($host === '') {
        return '';
    }
    $pos = strpos($host, '.');
    if ($pos === false) {
        return 'webdav.' . $host;
    }
    return substr($host, 0, $pos) . '.webdav' . substr($host, $pos);
}

/**
 * 其他协议连接地址：
 *   - SFTP：sftp://<endpoint>:8022（一代桶密钥可用；二代需实例级密钥）
 *   - WebDAV：https://<region>.webdav.rains3.com（仅二代）
 *   - 内网：<region>.internal.rains3.com/<bucket>（仅一代）
 */
function rainyunros_Connections($endpoint, $region, $clusterType, $bucketName = '')
{
    $host = rainyunros_EndpointHost($endpoint);
    $isCeph = rainyunros_IsCephCluster($clusterType);
    $region = (string) $region;
    return [
        'sftp' => $host !== '' ? 'sftp://' . $host . ':8022' : '',
        'webdav' => $isCeph && $host !== '' ? 'https://' . rainyunros_WebdavHost($host) : '',
        'internal' => !$isCeph && $region !== '' ? $region . '.internal.rains3.com' . ($bucketName !== '' ? '/' . $bucketName : '') : '',
        'sftp_supported' => true,
        'webdav_supported' => $isCeph,
        'internal_supported' => !$isCeph,
        'bucket_key_sftp_webdav' => !$isCeph,
    ];
}

function rainyunros_BucketIsCeph($params, $bucket)
{
    $cluster = rainyunros_ClusterType($bucket['Instance'] ?? []);
    if ($cluster === '') {
        $inst = rainyunros_GetInstance($params);
        if ($inst['ok']) {
            $cluster = rainyunros_ClusterType($inst['data'] ?? []);
        }
    }
    return rainyunros_IsCephCluster($cluster);
}

function rainyunros_get_overview($params)
{
    $inst = rainyunros_GetInstance($params, true);
    if (!$inst['ok']) {
        return rainyunros_Err($inst['msg']);
    }
    $buckets = rainyunros_FetchBuckets($params);
    $d = $inst['data'];
    $cluster = rainyunros_ClusterType($d);
    $flags = rainyunros_GenerationFlags($cluster);
    $endpoint = (string) ($d['public_api_url'] ?? '');
    $region = (string) ($d['Plan']['region'] ?? '');
    return rainyunros_Ok([
        'instance' => $d,
        'buckets' => $buckets,
        's3' => rainyunros_S3Info($d, $buckets),
        'status_text' => rainyunros_StatusText($d['Status'] ?? ''),
        'region_text' => rainyunros_RegionName($region),
        'connections' => rainyunros_Connections($endpoint, $region, $cluster),
        'cluster_type' => $flags['cluster_type'],
        'is_ceph' => $flags['is_ceph'],
        'generation' => $flags['generation'],
        'generation_text' => $flags['generation_text'],
        'server_time' => time(),
    ]);
}

function rainyunros_get_instance($params)
{
    $inst = rainyunros_GetInstance($params, true);
    if (!$inst['ok']) {
        return rainyunros_Err($inst['msg']);
    }
    $d = $inst['data'];
    $cluster = rainyunros_ClusterType($d);
    $flags = rainyunros_GenerationFlags($cluster);
    $endpoint = (string) ($d['public_api_url'] ?? '');
    $region = (string) ($d['Plan']['region'] ?? '');
    return rainyunros_Ok([
        'instance' => $d,
        's3' => rainyunros_S3Info($d, []),
        'status_text' => rainyunros_StatusText($d['Status'] ?? ''),
        'region_text' => rainyunros_RegionName($region),
        'connections' => rainyunros_Connections($endpoint, $region, $cluster),
        'cluster_type' => $flags['cluster_type'],
        'is_ceph' => $flags['is_ceph'],
        'generation' => $flags['generation'],
        'generation_text' => $flags['generation_text'],
    ]);
}

function rainyunros_get_buckets($params)
{
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return rainyunros_Err($inst['msg']);
    }
    $d = $inst['data'];
    $cluster = rainyunros_ClusterType($d);
    $flags = rainyunros_GenerationFlags($cluster);
    $endpoint = (string) ($d['public_api_url'] ?? '');
    $region = (string) ($d['Plan']['region'] ?? '');
    return rainyunros_Ok([
        'buckets' => rainyunros_FetchBuckets($params),
        'instance' => $d,
        's3' => rainyunros_S3Info($d, []),
        'connections' => rainyunros_Connections($endpoint, $region, $cluster),
        'region_text' => rainyunros_RegionName($region),
        'cluster_type' => $flags['cluster_type'],
        'is_ceph' => $flags['is_ceph'],
        'generation' => $flags['generation'],
        'generation_text' => $flags['generation_text'],
    ]);
}

function rainyunros_get_bucket($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    $inst = rainyunros_GetInstance($params);
    $s3 = rainyunros_S3Info($inst['data'] ?? [], [$b['bucket']]);
    // 与雨云控制台保持一致：优先使用桶详情里的节点区域
    if (!empty($b['bucket']['Instance']['Node']['Region'])) {
        $s3['region'] = $b['bucket']['Instance']['Node']['Region'];
        $s3['region_text'] = rainyunros_RegionName($s3['region']);
    }
    $cluster = rainyunros_ClusterType($b['bucket']['Instance'] ?? []);
    if ($cluster === '') {
        $cluster = rainyunros_ClusterType($inst['data'] ?? []);
    }
    $flags = rainyunros_GenerationFlags($cluster);
    $endpoint = (string) ($s3['endpoint'] ?? '');
    $region = (string) ($s3['region'] ?? '');
    return rainyunros_Ok([
        'bucket' => $b['bucket'],
        'ssl_certs' => $b['extra']['SSLCerts'] ?? [],
        'ssl_status' => $b['extra']['ssl_status'] ?? null,
        's3' => $s3,
        'cname_target' => rainyunros_EndpointHost($endpoint),
        'connections' => rainyunros_Connections($endpoint, $region, $cluster, (string) ($b['bucket']['name'] ?? '')),
        'cluster_type' => $flags['cluster_type'],
        'is_ceph' => $flags['is_ceph'],
        'generation' => $flags['generation'],
        'generation_text' => $flags['generation_text'],
    ]);
}

function rainyunros_create_bucket($params)
{
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return rainyunros_Err($inst['msg']);
    }
    $name = strtolower(trim((string) rainyunros_Post('name', '')));
    if (!preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $name)) {
        return rainyunros_Err('桶名须为 3-63 位小写字母、数字或连字符，且首尾为字母或数字');
    }
    if (strpos($name, 'rainyun') !== false || strpos($name, 'pbs') !== false) {
        return rainyunros_Err('桶名不能包含 rainyun 或 pbs');
    }
    $res = rainyunros_Api($params, 'POST', '/product/ros/bucket/', [
        'bucket_name' => $name,
        'instance_id' => (int) ($inst['data']['ID'] ?? 0)
        ]);
    if (!$res['ok']) {
        return rainyunros_Err('创建存储桶失败：' . $res['msg']);
    }
    $bucketId = (int) ($res['data']['id'] ?? ($res['data']['ID'] ?? 0));
    return rainyunros_Ok(['bucket' => $res['data'], 'bucket_id' => $bucketId], '创建成功');
}

function rainyunros_delete_bucket($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    $res = rainyunros_Api($params, 'DELETE', '/product/ros/bucket/' . $id . '/');
    if (!$res['ok']) {
        return rainyunros_Err('删除失败：' . $res['msg']);
    }
    return rainyunros_Ok(null, '删除成功');
}

function rainyunros_toggle_bucket_public($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    $res = rainyunros_Api($params, 'POST', '/product/ros/bucket/' . $id . '/toggle-public-access');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    $b2 = rainyunros_GetBucket($params, $id);
    return rainyunros_Ok(['bucket' => $b2['bucket'] ?? $b['bucket']], '操作成功');
}

function rainyunros_regenerate_keys($params)
{
    $type = (string) rainyunros_Post('type', 'instance');
    if ($type === 'bucket') {
        $id = (int) rainyunros_Post('bucket_id', 0);
        $b = rainyunros_GetBucket($params, $id);
        if (!$b['ok']) {
            return rainyunros_Err($b['msg']);
        }
        $res = rainyunros_Api($params, 'POST', '/product/ros/bucket/' . $id . '/regenerate-keys');
        if (!$res['ok']) {
            return rainyunros_Err($res['msg']);
        }
        $b2 = rainyunros_GetBucket($params, $id);
        return rainyunros_Ok(['bucket' => $b2['bucket'] ?? []], '密钥已重新生成');
    }
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return rainyunros_Err($inst['msg']);
    }
    $id = (int) ($inst['data']['ID'] ?? 0);
    $res = rainyunros_Api($params, 'POST', '/product/ros/instance/' . $id . '/regenerate-keys');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    $inst2 = rainyunros_GetInstance($params, true);
    return rainyunros_Ok(['instance' => $inst2['data'] ?? []], '密钥已重新生成');
}

function rainyunros_set_tag($params)
{
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return rainyunros_Err($inst['msg']);
    }
    $tag = trim((string) rainyunros_Post('tag', ''));
    $tagLen = function_exists('mb_strlen') ? mb_strlen($tag, 'UTF-8') : strlen($tag);
    if ($tag !== '' && ($tagLen < 2 || $tagLen > 32)) {
        return rainyunros_Err('备注须为 2-32 个字符');
    }
    $id = (int) ($inst['data']['ID'] ?? 0);
    $res = rainyunros_Api($params, 'PATCH', '/product/ros/instance/' . $id . '/tag', ['tag_name' => $tag]);
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(null, '保存成功');
}

function rainyunros_set_auto_renew($params)
{
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return rainyunros_Err($inst['msg']);
    }
    $on = rainyunros_Bool(rainyunros_Post('enable', '0'));
    $id = (int) ($inst['data']['ID'] ?? 0);
    $res = rainyunros_Api($params, 'POST', '/product/ros/instance/' . $id . '/renew/option', [
        'auto_renew_option' => $on
        ]);
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['enable' => $on], $on ? '已开启自动续费' : '已关闭自动续费');
}

function rainyunros_toggle_extra_accounting($params)
{
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return rainyunros_Err($inst['msg']);
    }
    $on = rainyunros_Bool(rainyunros_Post('enable', '0'));
    $id = (int) ($inst['data']['ID'] ?? 0);
    $res = rainyunros_Api($params, 'POST', '/product/ros/instance/' . $id . '/toggle-extra-accounting', [
        'is_enable' => $on
        ]);
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['enable' => $on], $on ? '已开启弹性计费' : '已关闭弹性计费');
}

function rainyunros_toggle_instance_public($params)
{
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return rainyunros_Err($inst['msg']);
    }
    $id = (int) ($inst['data']['ID'] ?? 0);
    $res = rainyunros_Api($params, 'POST', '/product/ros/instance/' . $id . '/toggle-public-access');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(null, '操作成功');
}

function rainyunros_get_plans($params)
{
    $res = rainyunros_Api($params, 'GET', '/product/ros/plans');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    $inst = rainyunros_GetInstance($params);
    $region = $inst['ok'] ? ($inst['data']['Plan']['region'] ?? '') : '';
    $list = [];
    foreach ((array) $res['data'] as $p) {
        if (!empty($p['is_selling']) && ($region === '' || ($p['region'] ?? '') === $region)) {
            $list[] = $p;
        }
    }
    return rainyunros_Ok(['plans' => $list, 'region' => $region]);
}

/* ====================================================================== */
/* 自定义接口：监控 / 统计                                                  */
/* ====================================================================== */

function rainyunros_get_monitor($params)
{
    $bucketId = (int) rainyunros_Post('bucket_id', 0);
    $start = (int) rainyunros_Post('start', 0);
    $end = (int) rainyunros_Post('end', 0);
    if ($end <= 0) {
        $end = time();
    }
    if ($start <= 0 || $start >= $end) {
        $start = $end - 86400;
    }
    $type = $bucketId > 0 ? 'bucket' : 'instance';
    if ($type === 'bucket') {
        $b = rainyunros_GetBucket($params, $bucketId);
        if (!$b['ok']) {
            return rainyunros_Err($b['msg']);
        }
    }
    $mon = rainyunros_GetMonitor($params, $type, $bucketId, $start, $end);
    if (!$mon['ok']) {
        return rainyunros_Err($mon['msg']);
    }
    $series = rainyunros_FmtMonitor($mon['data']);
    return rainyunros_Ok([
        'columns' => $mon['data']['Columns'] ?? [],
        'series' => $series,
        'start' => $start,
        'end' => $end
        ]);
}

function rainyunros_get_media_metrics($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持媒体处理');
    }
    $res = rainyunros_Api($params, 'GET', '/product/ros/bucket/' . $id . '/media-engine/metrics');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['metrics' => $res['data'] ?? []]);
}

function rainyunros_get_statistics($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    $type = (string) rainyunros_Post('type', 'file_bytes');
    $allow = ['file', 'file_bytes', 'client_ip', 'referrer', 'user_agent'];
    if (!in_array($type, $allow, true)) {
        $type = 'file_bytes';
    }
    $duration = (string) rainyunros_Post('duration', '24');
    $limit = (int) rainyunros_Post('limit', 20);
    $limit = max(1, min(200, $limit));
    $query = ['type' => $type, 'duration' => $duration, 'limit' => $limit];
    $date = trim((string) rainyunros_Post('date', ''));
    if ($date !== '') {
        $query['date'] = $date;
    }
    $res = rainyunros_Api($params, 'GET', '/product/ros/bucket/' . $id . '/statistics', null, $query);
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok([
        'list' => rainyunros_ListOf($res['data']),
        'type' => $type,
        'duration' => $duration
        ]);
}

/* ====================================================================== */
/* 自定义接口：存储桶设置                                                   */
/* ====================================================================== */

function rainyunros_save_setting($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    $setting = (string) rainyunros_Post('setting', '');
    $isCeph = rainyunros_BucketIsCeph($params, $b['bucket']);
    if (!$isCeph && in_array($setting, ['mediaengine', 'mirror', 'ua_restrict'], true)) {
        return rainyunros_Err('当前存储桶不支持该设置');
    }
    $payload = ['setting' => $setting];
    switch ($setting) {
        case 'domain':
            $payload['domain_list'] = rainyunros_Arr(rainyunros_Post('domain_list', ''));
            break;
        case 'ssl':
            $payload['ssl_settings'] = [
                'is_enable' => rainyunros_Bool(rainyunros_Post('is_enable', '0')),
                'is_force' => rainyunros_Bool(rainyunros_Post('is_force', '0'))
        ];
            break;
        case 'ip_restrict':
            $payload['ip_restrict_settings'] = [
                'is_enable' => rainyunros_Bool(rainyunros_Post('is_enable', '0')),
                'whitelist' => rainyunros_Arr(rainyunros_Post('whitelist', '')),
                'blacklist' => rainyunros_Arr(rainyunros_Post('blacklist', ''))
        ];
            break;
        case 'referer_restrict':
            $payload['referer_restrict_settings'] = [
                'is_enable' => rainyunros_Bool(rainyunros_Post('is_enable', '0')),
                'whitelist' => rainyunros_Arr(rainyunros_Post('whitelist', '')),
                'blacklist' => rainyunros_Arr(rainyunros_Post('blacklist', '')),
                'bypass_missing' => rainyunros_Bool(rainyunros_Post('bypass_missing', '0'))
        ];
            break;
        case 'ua_restrict':
            $payload['ua_restrict_settings'] = [
                'is_enable' => rainyunros_Bool(rainyunros_Post('is_enable', '0')),
                'whitelist' => rainyunros_Arr(rainyunros_Post('whitelist', '')),
                'blacklist' => rainyunros_Arr(rainyunros_Post('blacklist', '')),
                'bypass_missing' => rainyunros_Bool(rainyunros_Post('bypass_missing', '0'))
        ];
            break;
        case 'waf':
            $payload['waf_settings'] = [
                'is_enable' => rainyunros_Bool(rainyunros_Post('is_enable', '0')),
                'global_qps' => max(10, min(10000, (int) rainyunros_Post('global_qps', 100))),
                'per_ip_qps' => max(10, min(5000, (int) rainyunros_Post('per_ip_qps', 50))),
                'block_time' => max(10, min(7200, (int) rainyunros_Post('block_time', 300))),
                'global_js_check' => rainyunros_Bool(rainyunros_Post('global_js_check', '0')),
                'per_ip_js_check' => rainyunros_Bool(rainyunros_Post('per_ip_js_check', '0'))
        ];
            break;
        case 'gzip':
            $payload['gzip_settings'] = [
                'is_enable' => rainyunros_Bool(rainyunros_Post('is_enable', '0')),
                'compress_level' => max(1, min(5, (int) rainyunros_Post('compress_level', 3)))
        ];
            break;
        case 'mirror':
            $payload['mirror_settings'] = [
                'is_enable' => rainyunros_Bool(rainyunros_Post('is_enable', '0')),
                'mirror_url' => trim((string) rainyunros_Post('mirror_url', '')),
                'prefix' => trim((string) rainyunros_Post('prefix', '')),
                'origin_host' => trim((string) rainyunros_Post('origin_host', '')),
                'referer' => trim((string) rainyunros_Post('referer', '')),
                'user_agent' => trim((string) rainyunros_Post('user_agent', ''))
        ];
            break;
        case 'mediaengine':
            $payload['media_engine_settings'] = [
                'is_enable' => rainyunros_Bool(rainyunros_Post('is_enable', '0'))
        ];
            break;
        default:
            return rainyunros_Err('不支持的设置项');
    }
    // 第二代（Ceph）不支持 WAF 的 JS 验证，强制关闭，避免接口报错
    if ($isCeph && $setting === 'waf' && isset($payload['waf_settings'])) {
        $payload['waf_settings']['global_js_check'] = false;
        $payload['waf_settings']['per_ip_js_check'] = false;
    }
    $res = rainyunros_Api($params, 'PATCH', '/product/ros/bucket/' . $id . '/proxy', $payload);
    if (!$res['ok']) {
        return rainyunros_Err('保存失败：' . $res['msg']);
    }
    return rainyunros_Ok(null, '保存成功');
}

function rainyunros_get_lifecycle($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $res = rainyunros_Api($params, 'GET', '/product/ros/bucket/' . $id . '/lifecycle');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['list' => rainyunros_ListOf($res['data'])]);
}

function rainyunros_add_lifecycle($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $prefix = trim((string) rainyunros_Post('prefix', ''));
    $days = (int) rainyunros_Post('days', 30);
    if ($days < 1 || $days > 1800) {
        return rainyunros_Err('保留天数须为 1-1800');
    }
    $res = rainyunros_Api($params, 'POST', '/product/ros/bucket/' . $id . '/lifecycle', [
        'prefix' => $prefix,
        'days' => $days
        ]);
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['list' => rainyunros_ListOf($res['data'])], '添加成功');
}

function rainyunros_delete_lifecycle($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $ruleId = (string) rainyunros_Post('rule_id', '');
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $res = rainyunros_Api($params, 'DELETE', '/product/ros/bucket/' . $id . '/lifecycle/' . rawurlencode($ruleId));
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['list' => rainyunros_ListOf($res['data'])], '删除成功');
}

function rainyunros_get_offline_tasks($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $res = rainyunros_Api($params, 'GET', '/product/ros/bucket/' . $id . '/offline-download');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['list' => rainyunros_ListOf($res['data'])]);
}

function rainyunros_create_offline_task($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $urls = preg_split('/[\r\n]+/', (string) rainyunros_Post('urls', ''));
    $urls = array_values(array_filter(array_map('trim', $urls), function ($u) {
        return preg_match('#^https?://#i', $u);
    }));
    if (!$urls) {
        return rainyunros_Err('请填写至少一个 HTTP/HTTPS 地址');
    }
    if (count($urls) > 20) {
        return rainyunros_Err('单次最多提交 20 个地址');
    }
    $res = rainyunros_Api($params, 'POST', '/product/ros/bucket/' . $id . '/offline-download', [
        'urls' => $urls,
        'dest_prefix' => trim((string) rainyunros_Post('dest_prefix', '')),
        'force' => rainyunros_Bool(rainyunros_Post('force', '0'))
        ]);
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['task' => $res['data'] ?? []], '任务已提交');
}

function rainyunros_cancel_offline_task($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $taskId = (string) rainyunros_Post('task_id', '');
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $res = rainyunros_Api($params, 'DELETE', '/product/ros/bucket/' . $id . '/offline-download/' . rawurlencode($taskId));
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(null, '已取消');
}

function rainyunros_get_sync($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $res = rainyunros_Api($params, 'GET', '/product/ros/bucket/' . $id . '/sync');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['task' => $res['data'] ?? null]);
}

function rainyunros_create_sync($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $data = [
        'source_endpoint' => trim((string) rainyunros_Post('source_endpoint', '')),
        'source_bucket' => trim((string) rainyunros_Post('source_bucket', '')),
        'source_prefix' => trim((string) rainyunros_Post('source_prefix', '')),
        'source_region' => trim((string) rainyunros_Post('source_region', 'us-east-1')) ?: 'us-east-1',
        'source_access_key' => trim((string) rainyunros_Post('source_access_key', '')),
        'source_secret_key' => trim((string) rainyunros_Post('source_secret_key', '')),
        'force' => rainyunros_Bool(rainyunros_Post('force', '0')),
        'remove_orphans' => rainyunros_Bool(rainyunros_Post('remove_orphans', '0'))
        ];
    if ($data['source_endpoint'] === '' || $data['source_bucket'] === '' || $data['source_access_key'] === '' || $data['source_secret_key'] === '') {
        return rainyunros_Err('请填写源站地址、源桶、Access Key 和 Secret Key');
    }
    $res = rainyunros_Api($params, 'POST', '/product/ros/bucket/' . $id . '/sync', $data);
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['task' => $res['data'] ?? []], '同步任务已提交');
}

function rainyunros_retry_sync($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $res = rainyunros_Api($params, 'POST', '/product/ros/bucket/' . $id . '/sync/retry');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['task' => $res['data'] ?? []], '已重新提交');
}

function rainyunros_cancel_sync($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    if (!rainyunros_BucketIsCeph($params, $b['bucket'])) {
        return rainyunros_Err('当前存储桶不支持该功能');
    }
    $res = rainyunros_Api($params, 'DELETE', '/product/ros/bucket/' . $id . '/sync');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(null, '已取消同步');
}

function rainyunros_get_request_logs($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    $options = json_encode([
        'page' => max(1, (int) rainyunros_Post('page', 1)),
        'perPage' => max(1, min(100, (int) rainyunros_Post('per_page', 20)))
        ]);
    $res = rainyunros_Api($params, 'GET', '/product/ros/bucket/' . $id . '/request-log', null, ['options' => $options]);
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['data' => $res['data'] ?? []]);
}

function rainyunros_create_log_task($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    $from = (int) rainyunros_Post('from', 0);
    $to = (int) rainyunros_Post('to', 0);
    if ($from <= 0 || $to <= 0 || $to <= $from) {
        return rainyunros_Err('请选择正确的时间范围');
    }
    if ($to - $from > 32 * 86400) {
        return rainyunros_Err('日志时间范围最多 32 天');
    }
    $format = (string) rainyunros_Post('log_format', 'json');
    if (!in_array($format, ['json', 'logfmt'], true)) {
        $format = 'json';
    }
    $res = rainyunros_Api($params, 'POST', '/product/ros/bucket/' . $id . '/request-log', [
        'from' => $from,
        'to' => $to,
        'logFormat' => $format
        ]);
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    return rainyunros_Ok(['task' => $res['data'] ?? []], '日志任务已创建');
}

function rainyunros_get_log_link($params)
{
    $id = (int) rainyunros_Post('bucket_id', 0);
    $taskId = (int) rainyunros_Post('task_id', 0);
    $b = rainyunros_GetBucket($params, $id);
    if (!$b['ok']) {
        return rainyunros_Err($b['msg']);
    }
    // 请求 /link 获取带签名的临时下载地址。
    // 注意不能带 just_download=true，否则接口会 307 跳转到 S3，而不是返回 JSON。
    $res = rainyunros_Api($params, 'GET', '/product/ros/bucket/' . $id . '/request-log/' . $taskId . '/link');
    if (!$res['ok']) {
        return rainyunros_Err($res['msg']);
    }
    $data = $res['data'];
    $url = '';
    if (is_string($data)) {
        $url = $data;
    } elseif (is_array($data)) {
        $url = (string) ($data['url'] ?? ($data['downloadLink'] ?? ($data['download_link'] ?? '')));
    }
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return rainyunros_Err('日志文件尚未生成');
    }
    return rainyunros_Ok(['url' => $url]);
}

/* ====================================================================== */
/* 自定义接口：文件管理                                                     */
/* ====================================================================== */

/* ====================================================================== */
/* 基础辅助                                                               */
/* ====================================================================== */

function rainyunros_Config($params, $key)
{
    if (isset($params['configoptions'][$key]) && $params['configoptions'][$key] !== '') {
        return $params['configoptions'][$key];
    }
    return '';
}

function rainyunros_FieldValue($params, $field)
{
    if (isset($params['customfields'][$field])) {
        return $params['customfields'][$field];
    }
    return '';
}

/**
 * 读取原始 POST 数据。
 * 不使用 input()，因为全局 default_filter = cmf_remove_xss,trim 会把
 * JSON、文件名、URL 中的引号和 & 转义，导致接口参数被破坏。
 * 所有输出到前端的位置都会做 HTML 转义。
 */
function rainyunros_Post($key, $default = '')
{
    if (!array_key_exists($key, $_POST)) {
        return $default;
    }
    return $_POST[$key];
}

function rainyunros_SaveHostField($params, $field, $value)
{
    $productId = (int) ($params['productid'] ?? 0);
    $hostId = (int) ($params['hostid'] ?? 0);
    if ($productId <= 0 || $hostId <= 0) {
        return false;
    }
    try {
        $fieldId = Db::name('customfields')
            ->where('type', 'product')
            ->where('relid', $productId)
            ->where('fieldname', $field)
            ->value('id');
        if (empty($fieldId)) {
            $fieldId = Db::name('customfields')->insertGetId([
                'type' => 'product',
                'relid' => $productId,
                'fieldname' => $field,
                'fieldtype' => 'text',
                'adminonly' => 1,
                'create_time' => time()
        ]);
        }
        $exist = Db::name('customfieldsvalues')->where('fieldid', $fieldId)->where('relid', $hostId)->find();
        if (empty($exist)) {
            Db::name('customfieldsvalues')->insert([
                'fieldid' => $fieldId,
                'relid' => $hostId,
                'value' => (string) $value,
                'create_time' => time()
        ]);
        } else {
            Db::name('customfieldsvalues')->where('id', $exist['id'])->update(['value' => (string) $value]);
        }
        return true;
    } catch (\Exception $e) {
        return false;
    }
}

function rainyunros_ApiBase($params)
{
    $host = trim((string) ($params['server_host'] ?? ''));
    if ($host === '') {
        $host = 'https://api.v2.rainyun.com';
    }
    if (strpos($host, '://') === false) {
        $host = 'https://' . $host;
    }
    $host = rtrim($host, '/');
    if (preg_match('#^https?://api\.rainyun\.com$#i', $host)) {
        $host = 'https://api.v2.rainyun.com';
    }
    return $host;
}

function rainyunros_Request($params, $method, $path, $body = null, $query = null, $timeout = 30)
{
    $base = rainyunros_ApiBase($params);
    $url = $base . $path;
    if (!empty($query)) {
        $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    $headers = [
        'Accept: application/json',
        'x-api-key: ' . trim((string) ($params['server_password'] ?? '')),
        'User-Agent: Mofang-RainyunROS/1.0'
        ];
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    if ($body !== null) {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
            $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
        }
        $json = json_encode($body, $flags);
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    } elseif (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, '');
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($err) {
        return ['ok' => false, 'msg' => '网络错误：' . $err, 'http' => 0, 'raw' => ''];
    }
    $json = json_decode((string) $raw, true);
    if ($http < 200 || $http >= 300) {
        $msg = '';
        if (is_array($json)) {
            $msg = (string) ($json['message'] ?? ($json['msg'] ?? ''));
        }
        if ($msg === '') {
            $msg = 'HTTP ' . $http;
        }
        return ['ok' => false, 'msg' => $msg, 'http' => $http, 'raw' => $raw, 'json' => $json];
    }
    if (!is_array($json)) {
        return ['ok' => true, 'data' => null, 'http' => $http, 'raw' => $raw];
    }
    $code = isset($json['code']) ? (int) $json['code'] : 200;
    if ($code !== 200) {
        return ['ok' => false, 'msg' => (string) ($json['message'] ?? ('接口返回错误码 ' . $code)), 'http' => $http, 'raw' => $raw, 'json' => $json];
    }
    return ['ok' => true, 'data' => $json['data'] ?? null, 'http' => $http, 'raw' => $raw, 'json' => $json];
}

function rainyunros_Api($params, $method, $path, $body = null, $query = null, $timeout = 30)
{
    return rainyunros_Request($params, $method, $path, $body, $query, $timeout);
}

function rainyunros_GetInstance($params, $force = false)
{
    static $cache = [];
    $hostId = (int) ($params['hostid'] ?? 0);
    if ($force) {
        unset($cache[$hostId]);
    }
    if (!$force && isset($cache[$hostId])) {
        return $cache[$hostId];
    }
    $id = (int) rainyunros_FieldValue($params, 'vserverid');
    if ($id <= 0) {
        return ['ok' => false, 'msg' => '产品尚未开通，缺少实例 ID'];
    }
    $res = rainyunros_Api($params, 'GET', '/product/ros/instance/' . $id . '/');
    if (!$res['ok']) {
        return $res;
    }
    $data = $res['data'];
    $inst = isset($data['Data']) ? $data['Data'] : $data;
    if (!is_array($inst)) {
        return ['ok' => false, 'msg' => '实例数据异常'];
    }
    $result = ['ok' => true, 'data' => $inst, 'extra' => $data];
    $cache[$hostId] = $result;
    return $result;
}

function rainyunros_GetBucket($params, $bucketId)
{
    $bucketId = (int) $bucketId;
    if ($bucketId <= 0) {
        return ['ok' => false, 'msg' => '存储桶 ID 错误'];
    }
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return $inst;
    }
    $instanceId = (int) ($inst['data']['ID'] ?? 0);
    $res = rainyunros_Api($params, 'GET', '/product/ros/bucket/' . $bucketId . '/');
    if (!$res['ok']) {
        return ['ok' => false, 'msg' => '存储桶不存在或无权访问：' . $res['msg']];
    }
    $data = $res['data'];
    $bucket = isset($data['Data']) ? $data['Data'] : $data;
    if (!is_array($bucket)) {
        return ['ok' => false, 'msg' => '存储桶数据异常'];
    }
    if (isset($bucket['instance_id']) && (int) $bucket['instance_id'] !== $instanceId) {
        return ['ok' => false, 'msg' => '无权访问该存储桶'];
    }
    return ['ok' => true, 'bucket' => $bucket, 'extra' => $data];
}

function rainyunros_S3Info($instance, $buckets)
{
    $endpoint = (string) ($instance['public_api_url'] ?? '');
    $region = (string) ($instance['Plan']['region'] ?? '');
    $endpointHost = preg_replace('#^https?://#', '', rtrim($endpoint, '/'));
    $list = [];
    foreach ((array) $buckets as $b) {
        if (!empty($b['name'])) {
            $list[] = [
                'id' => (int) ($b['id'] ?? 0),
                'name' => $b['name'],
                'public_url' => $endpointHost !== '' ? ('https://' . $b['name'] . '.' . $endpointHost) : ''
        ];
        }
    }
    return [
        'endpoint' => $endpointHost,
        'region' => $region,
        'region_text' => rainyunros_RegionName($region),
        'access_key' => (string) ($instance['access_key'] ?? ''),
        'secret_key' => (string) ($instance['secret_key'] ?? ''),
        'buckets' => $list
        ];
}

function rainyunros_FetchBuckets($params)
{
    $inst = rainyunros_GetInstance($params);
    if (!$inst['ok']) {
        return [];
    }
    $instanceId = (int) ($inst['data']['ID'] ?? 0);
    $out = [];
    $page = 1;
    do {
        $res = rainyunros_Api($params, 'GET', '/product/ros/bucket/', null, [
            'options' => json_encode(['page' => $page, 'perPage' => 100])
        ]);
        if (!$res['ok']) {
            break;
        }
        $data = $res['data'];
        $records = isset($data['Records']) && is_array($data['Records']) ? $data['Records'] : (is_array($data) && isset($data[0]) ? $data : []);
        foreach ($records as $b) {
            if ((int) ($b['instance_id'] ?? 0) === $instanceId) {
                $out[] = $b;
            }
        }
        $total = (int) ($data['TotalRecords'] ?? count($records));
        $page++;
    } while (count($records) >= 100 && $page <= 10 && count($out) < $total);
    usort($out, function ($a, $b) {
        return (int) ($a['create_date'] ?? 0) - (int) ($b['create_date'] ?? 0);
    });
    return $out;
}

function rainyunros_GetMonitor($params, $type, $bucketId, $start, $end)
{
    if ($type === 'bucket') {
        $b = rainyunros_GetBucket($params, $bucketId);
        if (!$b['ok']) {
            return $b;
        }
        $path = '/product/ros/bucket/' . (int) $bucketId . '/monitor';
    } else {
        $inst = rainyunros_GetInstance($params);
        if (!$inst['ok']) {
            return $inst;
        }
        $path = '/product/ros/instance/' . (int) ($inst['data']['ID'] ?? 0) . '/monitor';
    }
    $res = rainyunros_Api($params, 'GET', $path, null, [
        'start_date' => (int) $start,
        'end_date' => (int) $end
        ], 60);
    if (!$res['ok']) {
        return $res;
    }
    return ['ok' => true, 'data' => $res['data'] ?? []];
}

function rainyunros_FmtMonitor($data)
{
    $columns = isset($data['Columns']) ? (array) $data['Columns'] : [];
    $values = isset($data['Values']) ? (array) $data['Values'] : [];
    $index = [];
    foreach ($columns as $i => $c) {
        $index[strtolower((string) $c)] = $i;
    }
    $find = function ($needles) use ($index) {
        foreach ($index as $name => $i) {
            foreach ($needles as $n) {
                if (strpos($name, $n) !== false) {
                    return $i;
                }
            }
        }
        return -1;
    };
    $iTime = $find(['time', 'date', 'timestamp']);
    $iStorage = $find(['storage', 'usage', 'used', 'space']);
    $iSent = $find(['sent', 'out']);
    $iRecv = $find(['received', 'recv', 'in']);
    $iReq = $find(['request', 'qps']);
    $iObj = $find(['object']);
    $out = ['time' => [], 'storage' => [], 'sent' => [], 'received' => [], 'requests' => [], 'objects' => []];
    foreach ($values as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out['time'][] = $iTime >= 0 && isset($row[$iTime]) ? (int) $row[$iTime] : 0;
        $out['storage'][] = $iStorage >= 0 && isset($row[$iStorage]) ? (float) $row[$iStorage] : 0;
        $out['sent'][] = $iSent >= 0 && isset($row[$iSent]) ? (float) $row[$iSent] : 0;
        $out['received'][] = $iRecv >= 0 && isset($row[$iRecv]) ? (float) $row[$iRecv] : 0;
        $out['requests'][] = $iReq >= 0 && isset($row[$iReq]) ? (float) $row[$iReq] : 0;
        $out['objects'][] = $iObj >= 0 && isset($row[$iObj]) ? (float) $row[$iObj] : 0;
    }
    return $out;
}

function rainyunros_BillingCycle($cycle)
{
    switch ($cycle) {
        case 'monthly':
            return ['duration' => 1, 'try' => false];
        case 'quarterly':
            return ['duration' => 3, 'try' => false];
        case 'semiannually':
            return ['duration' => 6, 'try' => false];
        case 'annually':
            return ['duration' => 12, 'try' => false];
        case 'ontrial':
            return ['duration' => 1, 'try' => true];
        default:
            return ['duration' => 1, 'try' => false];
    }
}

function rainyunros_Arr($value)
{
    if (is_array($value)) {
        return array_values($value);
    }
    if (is_object($value)) {
        return [];
    }
    $value = trim((string) $value);
    if ($value === '') {
        return [];
    }
    $json = json_decode($value, true);
    if (is_array($json)) {
        return array_values($json);
    }
    return array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', $value)), 'strlen'));
}

function rainyunros_Bool($value)
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_array($value) || is_object($value)) {
        return false;
    }
    $value = strtolower(trim((string) $value));
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

/**
 * 兼容 data 直接为数组、{items:[]}、{Records:[]} 等返回结构
 */
function rainyunros_ListOf($data)
{
    if (!is_array($data)) {
        return [];
    }
    if (isset($data['items']) && is_array($data['items'])) {
        return array_values($data['items']);
    }
    if (isset($data['Records']) && is_array($data['Records'])) {
        return array_values($data['Records']);
    }
    if (isset($data['records']) && is_array($data['records'])) {
        return array_values($data['records']);
    }
    if (isset($data[0]) || $data === []) {
        return array_values($data);
    }
    return [];
}

function rainyunros_StatusText($status)
{
    $map = [
        'running' => '运行中',
        'stopped' => '已停止',
        'creating' => '创建中',
        'processing' => '处理中',
        'expired' => '已过期',
        'suspended' => '已暂停',
        'banned' => '已封禁'
        ];
    return $map[strtolower((string) $status)] ?? ('状态：' . $status);
}

function rainyunros_RegionName($region)
{
    $map = [
        'cn-nb1' => '浙江宁波',
        'cn-sy1' => '湖北十堰',
        'cn-zj1' => '江苏镇江'
        ];
    return $map[$region] ?? $region;
}

function rainyunros_Ok($data = null, $msg = '')
{
    return ['status' => 'success', 'msg' => $msg, 'data' => $data];
}

function rainyunros_Err($msg)
{
    return ['status' => 'error', 'msg' => $msg];
}
