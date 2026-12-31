<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServerSave;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Services\ServerService;
use App\Support\RealityDestProber;
use App\Support\ServerCertificate;
use App\Support\ServerTransport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManageController extends Controller
{
    public function getNodes(Request $request)
    {
        $nodes = ServerService::getAllServers();
        $traffic = ServerService::getMonthlyTrafficMap();
        $groupIds = $nodes->flatMap(fn ($node) => $node->group_ids ?? [])->unique()->all();
        $groups = ServerGroup::whereIn('id', $groupIds)->get(['name', 'id'])->keyBy('id');
        $routeIds = $nodes->flatMap(fn ($node) => $node->route_ids ?? [])->unique()->values();
        $resolverIds = $routeIds->isEmpty() ? [] : \App\Models\ServerRoute::whereIn('id', $routeIds)
            ->where('action', 'resolve')->pluck('id')->all();
        $servers = $nodes->map(function ($item) use ($groups, $resolverIds, $traffic) {
            ['u' => $item->u, 'd' => $item->d] =
                ServerService::resolveEffectiveMonthlyTraffic($item, $traffic[$item->id] ?? []);
            $item['groups'] = collect($item['group_ids'] ?? [])->map(fn ($id) => $groups->get($id))
                ->filter()->sortBy('id')->values();
            $data = $item->makeVisible('cdn_settings')->toArray();
            $data['dns_capability_pending'] = array_intersect($item->route_ids ?? [], $resolverIds)
                && !\App\Support\PanelDnsRoute::confirmed($item);
            if (\App\Support\Hysteria2PortHopping::isHy2($data, $data['type'])) {
                $data['server_port'] = \App\Support\Hysteria2PortHopping::serverPort($data);
                if (isset($data['cdn_settings']['server'])) {
                    $data['cdn_settings']['server']['server_port'] = \App\Support\Hysteria2PortHopping::serverPort($data['cdn_settings']['server']);
                }
            }
            // Nested form fields must start on a JSON object. Named properties
            // assigned to [] by react-hook-form disappear during JSON.stringify.
            // Convert after toArray(), otherwise the model's array cast restores [].
            $data['cert_config'] = (object) ServerCertificate::normalize($data['cert_config'] ?? null);
            $data['protocol_settings'] = ServerTransport::forEditor($data['protocol_settings']);
            if (isset($data['cdn_settings']['server'])) {
                $data['cdn_settings']['server']['protocol_settings'] = ServerTransport::forEditor(
                    $data['cdn_settings']['server']['protocol_settings']
                );
            }
            return $data;
        });
        return $this->success($servers);
    }

    public function sort(Request $request)
    {
        ini_set('post_max_size', '1m');
        $params = $request->validate([
            '*.id' => 'numeric',
            '*.order' => 'numeric'
        ]);

        try {
            DB::beginTransaction();
            collect($params)->each(function ($item) {
                if (isset($item['id']) && isset($item['order'])) {
                    Server::where('id', $item['id'])->update(['sort' => $item['order']]);
                }
            });
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '保存失败']);

        }
        return $this->success(true);
    }

    public function save(ServerSave $request)
    {
        $params = \App\Support\CustomKernelConfig::preserveObjects($request->validated(), $request->getContent());
        $params = \App\Support\Hysteria2PortHopping::normalize($params);
        if (array_key_exists('group_ids', $params)) {
            $params['group_ids'] = Server::normalizeGroupIds($params['group_ids']);
        }
        if (isset($params['cdn_settings']['server'])) {
            $params['cdn_settings']['server']['protocol_settings'] = Server::normalizeProtocolSettings(
                $params['type'], $params['cdn_settings']['server']['protocol_settings']
            );
        }
        if (isset($params['cdn_settings'])) {
            $params['cdn_settings']['enabled'] = (bool) ($params['cdn_settings']['enabled'] ?? false);
        }
        $originalGroups = $params['original_group_ids'] ?? null;
        unset($params['original_group_ids']);
        return DB::transaction(function () use ($request, $params, $originalGroups) {
            if (!empty($params['parent_id']) && ((int) $params['parent_id'] === (int) $request->input('id')
                || !Server::query()->lockForUpdate()->find($params['parent_id'], ['id']))) {
                return $this->fail([422, '请选择有效的父节点']);
            }
            if ($request->input('id')) {
                $server = Server::query()->lockForUpdate()->find($request->input('id'));
                if (!$server) return $this->fail([400202, '服务器不存在']);
                if ($originalGroups !== null && array_key_exists('group_ids', $params)) {
                    $expected = Server::normalizeGroupIds($originalGroups);
                    $current = Server::normalizeGroupIds($server->group_ids);
                    if (count($current) !== count($expected) || array_diff($expected, $current)) {
                        return $this->fail([409, '该节点的权限组已被修改，请重新打开编辑窗口，确认最新权限组后再保存']);
                    }
                }
                $server->update($params);
            } else {
                Server::create($params);
            }
            return $this->success(true);
        }, 3);
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer',
            'show' => 'nullable|integer',
            'machine_id' => 'nullable|integer',
            'enabled' => 'nullable|boolean',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        if (array_key_exists('show', $params)) {
            $server->show = (int) $params['show'];
        }
        if (array_key_exists('machine_id', $params)) {
            $server->machine_id = $params['machine_id'] ?: null;
        }
        if (array_key_exists('enabled', $params)) {
            $server->enabled = (bool) $params['enabled'];
        }

        if (!$server->save()) {
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    /**
     * 删除
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);
        return $this->deleteNodes([(int) $request->id], true);
    }

    /**
     * 批量删除节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchDelete(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要删除的节点']);
        }

        return $this->deleteNodes($ids);
    }

    private function deleteNodes(array $ids, bool $single = false)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($ids, $single) {
            $nodes = Server::query()->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($single && $nodes->isEmpty()) return $this->fail([400202, '服务器不存在']);
            if (Server::query()->whereIntegerInRaw('parent_id', $ids)->whereIntegerNotInRaw('id', $ids)->exists()) {
                return $this->fail([422, '请先迁移或一并删除子节点']);
            }
            foreach ($nodes as $node) {
                if ($node->delete() === false) throw new \RuntimeException('Node deletion cancelled');
            }
            return $this->success(true);
        }, 3);
    }

    /**
     * 重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function resetTraffic(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        try {
            ServerService::resetMonthlyTraffic([$server->id]);
            
            Log::info("Server {$server->id} ({$server->name}) traffic reset by admin");
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '重置失败']);
        }
    }

    /**
     * 批量重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchResetTraffic(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要重置的节点']);
        }

        try {
            ServerService::resetMonthlyTraffic($ids);
            
            Log::info("Servers " . implode(',', $ids) . " traffic reset by admin");
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量重置失败']);
        }
    }

    /**
     * 批量更新节点属性（show等）
     */
    public function batchUpdate(Request $request)
    {
        if ($request->hasAny(['group_action', 'group_ids'])) {
            return $this->batchUpdateGroups($request);
        }

        $params = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
            'show' => 'nullable|integer|in:0,1',
            'enabled' => 'nullable|boolean',
            'machine_id' => 'nullable|integer',
        ]);

        $ids = $params['ids'];
        if (empty($ids)) {
            return $this->fail([400, '请选择要更新的节点']);
        }

        $update = [];
        if (array_key_exists('show', $params) && $params['show'] !== null) {
            $update['show'] = (int) $params['show'];
        }
        if (array_key_exists('enabled', $params) && $params['enabled'] !== null) {
            $update['enabled'] = (bool) $params['enabled'];
        }
        if (array_key_exists('machine_id', $params)) {
            $update['machine_id'] = $params['machine_id'] ?: null;
        }

        if (empty($update)) {
            return $this->fail([400, '没有可更新的字段']);
        }

        try {
            $servers = Server::whereIn('id', $ids)->get();
            DB::transaction(function () use ($servers, $update) {
                /** @var Server $server */
                foreach ($servers as $server) {
                    $server->update($update);
                }
            });
            return $this->success(true);
        } catch (\App\Exceptions\ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量更新失败']);
        }
    }

    private function batchUpdateGroups(Request $request)
    {
        if ($request->hasAny(['show', 'enabled', 'machine_id'])) {
            return $this->fail([422, '权限组不能与其他批量操作同时修改']);
        }
        $request->validate(['group_action' => 'required|string|in:add,remove']);
        $ids = [];
        foreach (['ids', 'group_ids'] as $field) {
            $values = $request->input($field);
            if (!is_array($values) || !array_is_list($values) || !$values) {
                return $this->fail([422, "$field 必须为非空 ID 列表"]);
            }
            foreach ($values as $value) {
                if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)
                    || (int) $value <= 0 || (string) (int) $value !== ltrim((string) $value, '0')) {
                    return $this->fail([422, "$field 中的 ID 必须为正整数"]);
                }
                $ids[$field][(int) $value] = (int) $value;
            }
        }
        $nodeIds = array_values($ids['ids']);
        $groupIds = array_values($ids['group_ids']);
        if (count($nodeIds) > 500) {
            return $this->fail([422, '一次最多选择 500 台节点']);
        }
        $add = $request->input('group_action') === 'add';
        return DB::transaction(function () use ($nodeIds, $groupIds, $add) {
            ServerGroup::acquireSqliteWriteLock();
            $groups = ServerGroup::query()->whereIntegerInRaw('id', $groupIds)->orderBy('id')->sharedLock()->pluck('id');
            $nodes = Server::query()->whereIntegerInRaw('id', $nodeIds)->orderBy('id')->lockForUpdate()->get();
            $missingNodes = array_values(array_diff($nodeIds, $nodes->modelKeys()));
            $missingGroups = array_values(array_diff($groupIds, $groups->all()));
            if ($missingNodes || $missingGroups) {
                return $this->fail([409, '选中的节点或权限组已不存在，请刷新后重新选择'], [
                    'missing_node_ids' => $missingNodes, 'missing_group_ids' => $missingGroups,
                ]);
            }

            $selected = array_map('strval', $groupIds);
            $changed = $empty = 0;
            foreach ($nodes as $node) {
                $before = Server::normalizeGroupIds($node->group_ids);
                $after = $add ? array_merge($before, array_diff($selected, $before))
                    : array_values(array_diff($before, $selected));
                if ($before === $after) {
                    continue;
                }
                $node->group_ids = $after;
                if (!$node->save()) {
                    throw new \RuntimeException('保存节点权限组失败');
                }
                $changed++;
                if (!$after) {
                    $empty++;
                }
            }
            return $this->success([
                'selected_count' => count($nodeIds), 'changed_count' => $changed,
                'unchanged_count' => count($nodeIds) - $changed, 'became_empty_count' => $empty,
            ]);
        }, 3);
    }

    /**
     * 复制节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function copy(Request $request)
    {
        $server = Server::find($request->input('id'));
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        $copiedServer = $server->replicate();
        $copiedServer->show = 0;
        $copiedServer->enabled = false;
        $copiedServer->machine_id = null;
        $copiedServer->code = null;
        $copiedServer->u = 0;
        $copiedServer->d = 0;
        $copiedServer->monthly_traffic_reset_month = null;
        $copiedServer->monthly_traffic_offset_u = 0;
        $copiedServer->monthly_traffic_offset_d = 0;
        $copiedServer->save();

        return $this->success(true);
    }

    /**
     * Generate ECH (Encrypted Client Hello) key pair.
     * Returns PEM-encoded ECH key (server-side) and ECH config (client-side).
     */
    public function generateEchKey(Request $request)
    {
        $publicName = $request->input('public_name', 'ech.example.com');
        if (strlen($publicName) < 1 || strlen($publicName) > 253) {
            throw new ApiException('public_name must be a valid domain (1-253 bytes)');
        }

        // Generate X25519 key pair
        $privateKey = random_bytes(32);
        $publicKey = sodium_crypto_scalarmult_base($privateKey);

        $configId = random_int(0, 255);

        // Build ECHConfigContents (draft-ietf-tls-esni-18)
        $contents = '';
        $contents .= pack('C', $configId);                // config_id
        $contents .= pack('n', 0x0020);                   // kem_id: DHKEM(X25519)
        $contents .= pack('n', 32) . $publicKey;          // public_key (length-prefixed)
        // cipher_suites: 2 suites × 4 bytes = 8 bytes
        $contents .= pack('n', 8);                        // cipher_suites byte length
        $contents .= pack('nn', 0x0001, 0x0001);          // HKDF-SHA256 + AES-128-GCM
        $contents .= pack('nn', 0x0001, 0x0003);          // HKDF-SHA256 + ChaCha20Poly1305
        $contents .= pack('C', 0);                        // max_name_length
        $contents .= pack('C', strlen($publicName)) . $publicName;
        $contents .= pack('n', 0);                        // extensions: empty

        // ECHConfig = version(2) + length(2) + contents
        $echConfig = pack('n', 0xfe0d) . pack('n', strlen($contents)) . $contents;

        // ECHConfigList = total_length(2) + configs
        $echConfigList = pack('n', strlen($echConfig)) . $echConfig;

        // ECH Keys = private_key_len(2) + key(32) + config_len(2) + config
        $echKeysPayload = pack('n', 32) . $privateKey . pack('n', strlen($echConfig)) . $echConfig;

        $keyPem = "-----BEGIN ECH KEYS-----\n"
            . chunk_split(base64_encode($echKeysPayload), 64, "\n")
            . "-----END ECH KEYS-----";

        $configPem = "-----BEGIN ECH CONFIGS-----\n"
            . chunk_split(base64_encode($echConfigList), 64, "\n")
            . "-----END ECH CONFIGS-----";

        return $this->success([
            'key' => $keyPem,
            'config' => $configPem,
        ]);
    }

    /**
     * Probe a Reality dest target from the panel server.
     */
    public function probeRealityDest(Request $request, RealityDestProber $prober)
    {
        $validated = $request->validate([
            'dest' => 'nullable|string|max:255',
            'server_name' => 'nullable|string|max:255',
            'server_port' => 'nullable|integer|min:1|max:65535',
        ]);

        try {
            $result = $prober->probe(
                $validated['dest'] ?? null,
                $validated['server_name'] ?? null,
                $validated['server_port'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return $this->fail([422, $e->getMessage()]);
        }

        return $this->success($result);
    }
}
