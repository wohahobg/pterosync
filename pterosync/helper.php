<?php


use Illuminate\Database\Capsule\Manager as Capsule;

class PteroSyncInstance
{
    private static PteroSyncInstance|null $instance = null;
    public $swap_as_gb = false;
    public $disk_as_gb = false;
    public $memory_as_gb = false;
    public $show_server_information = false;
    public $enable_client_area_password_changer = true;
    public $enable_whmcs_user_sync = false;

    public $allow_startup_edit = false;
    public $allow_variables_edit = false;

    public $game_panel = "pterodactyl";

   // public $server_port_offset = 0;

    public $dynamic_variables = [];

    public $dynamic_environment_array = [];

    public $jsPath = '';
    public $cssPath = '';

    public array $panelCurlConfig = [
        'user' => 'PteroSync',
        'accept' => 'Application/vnd.pterodactyl.v1+json'
    ];

    public array $curlRequestSettings = [
        'pterodactyl' => [
            'user' => 'PteroSync',
            'accept' => 'Application/vnd.pterodactyl.v1+json'
        ],
        'wisp' => [
            'user' => 'WISP',
            'accept' => 'Application/vnd.wisp.v1+json',
        ]
    ];

    public $fetchingPagination = [];
    /**
     * @var true
     */
    public bool $fetching = true;
    public int $fetchingNextPage = 1;
    public array $fetchedResults = [];
    public array $hooksData = [];
    public bool $use_alias_ip = false;
    public $service_id = 0;
    /**
     * @var false|mixed
     */
    public $dedicated_ip = false;
    public string $server_ip = "0";
    public int $server_port = 0;
    public string|bool $server_alias_ip = false;
    /**
     * @var array|mixed
     */
    public array $node = [];
    public array $node_allocations = [];
    public array $variables = [];
    private array|false $server = false;

    public function __construct()
    {

        global $CONFIG;
        $data = file_get_contents(dirname(__FILE__) . '/config.json');
        $data = json_decode($data, true);
        if (!$data) {
            throw new Exception('PteroSync Config file not valid json format!');
        }
        foreach ($data as $key => $value) {
            $this->$key = $value;
        }
        if (isset($this->curlRequestSettings[$this->game_panel])) {
            $this->panelCurlConfig = $this->curlRequestSettings[$this->game_panel];
        }

        $whmcsBaseUrl = rtrim($CONFIG['SystemURL'], '/');
        $this->jsPath = $whmcsBaseUrl . '/modules/servers/pterosync/pterosync.js?v=' . time();
        $this->cssPath = $whmcsBaseUrl . '/modules/servers/pterosync/pterosync.css?v=' . time();
    }


    public static function get(): ?PteroSyncInstance
    {
        if (self::$instance === null) {
            self::$instance = new PteroSyncInstance();
        }
        return self::$instance;
    }

    public function getServer()
    {
        if (!$this->server) {
            $server = Capsule::table('tblservers')
                ->where('type', 'pterosync')
                ->first();
            $this->server = [
                'serverhostname' => $server->hostname,
                'serverusername' => $server->username,
                'serverpassword' => decrypt($server->password),
                'serveraccesshash' => $server->accesshash,
                'serversecure' => $server->secure,
                'serverport' => $server->port,
            ];
        }
        return $this->server;
    }

    public function getClient($userId)
    {
        if (isset($_SESSION['uid'])) return $this->getClientById($_SESSION['uid']);
        $client = Capsule::table('tblusers_clients')
            ->where('auth_user_id', '=', $userId)
            ->orderBy('last_login', 'desc')
            ->first();
        if ($client) return $this->getClientById($client->client_id);
        logModuleCall("PteroSync-WHMCS", 'Could not find valid client for the given user id.', ['userId' => $userId], '', '');
        return false;
    }

    private function getClientById($id)
    {
        try {
            return WHMCS\User\Client::findOrFail($id);
        } catch (Exception $e) {
            logModuleCall("PteroSync-WHMCS", 'Could not find valid client data for the given client id.', ['clientId' => $id], '', '');
            return false;
        }

    }

    public function changePterodactylPassword($userResult, $params, $password)
    {
        $updateResult = pteroSyncApplicationApi($params, 'users/' . $userResult['attributes']['id'], [
            'username' => $userResult['attributes']['username'],
            'email' => $userResult['attributes']['email'],
            'first_name' => $userResult['attributes']['first_name'],
            'last_name' => $userResult['attributes']['last_name'],
            'password' => $password
        ], 'PATCH');
        if ($updateResult['status_code'] !== 200) throw new Exception('Failed to change password, received error code: ' . $updateResult['status_code'] . '.');
    }

    public function updatePterodactylUserData($userResult, $params, $column): void
    {
        $defaultAttributes = [
            'username' => $userResult['attributes']['username'],
            'email' => $userResult['attributes']['email'],
            'first_name' => $userResult['attributes']['first_name'],
            'last_name' => $userResult['attributes']['last_name'],
        ];
        $arr = array_merge($defaultAttributes, $column);

        $updateResult = pteroSyncApplicationApi($params, 'users/' . $userResult['attributes']['id'], $arr, 'PATCH');

        if ($updateResult['status_code'] !== 200) {
            $message = 'Failed to change ' . json_encode($column) . ', received error code: ' . $updateResult['status_code'] . '.';
            if (isset($updateResult['errors']) && is_array($updateResult['errors'])) {
                $message = 'Failed to update user details: ';
                foreach ($updateResult['errors'] as $error) {
                    $message .= $error['detail'] . '<br>';
                }
            }
            throw new Exception($message);
        }

    }

    public function getPterodactylUser($params, array $client = [], $create = true)
    {
        $userResult = pteroSyncApplicationApi($params, 'users/external/' . $client['id']);
        if ($userResult['status_code'] === 404) {
            if (!isset($client['email'])) return $userResult;

            if (PteroSyncInstance::get()->game_panel == 'wisp') {
                $userResult = pteroSyncApplicationApi($params, 'users?search=' . urlencode($client['email']));
            } elseif (PteroSyncInstance::get()->game_panel == 'pterodactyl') {
                $userResult = pteroSyncApplicationApi($params, 'users?filter[email]=' . urlencode($client['email']));
            }

            if ($create === true && $userResult['meta']['pagination']['total'] === 0) {
                $userResult = $this->createPteroUser($client, $params);
            } else {
                if ($userResult['meta']['pagination']['total'] === 0) {
                    $userResult['status_code'] = 404;
                }
                if ($userResult['status_code'] !== 404) {
                    foreach ($userResult['data'] as $key => $value) {
                        if (strtolower($value['attributes']['email']) == strtolower($client['email'])) {
                            $userResult = $value;
                            $userResult['status_code'] = 200;
                            //Let's update the external_id to match the actual client id.
                            $arr['external_id'] = (string)$client['id'];
                            if (isset($client['password'])) {
                                $arr['password'] = $client['password'];
                            }
                            $this->updatePterodactylUserData($userResult, $params, $arr);
                            break;
                        }
                    }
                }

                if ($userResult['status_code'] === 404) {
                    $userResult = $this->createPteroUser($client, $params);
                }

            }
        }
        return $userResult;
    }


    public function addFileLog($data, $title = 'Log')
    {
        $logDir = __DIR__ . '/log';
        $file = sprintf('%s/.%s-%s.log', $logDir, $this->service_id, date('Y-m-d'));

        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
            chown($logDir, fileowner(__FILE__));
            chgrp($logDir, filegroup(__FILE__));
        }
        $content = PHP_EOL;
        $content .= PHP_EOL;
        $content .= 'START: ' . $title . PHP_EOL;
        $content .= 'Time: ' . date('Y-m-d H:i:s');
        $content .= PHP_EOL;
        $content .= print_r($data, true);
        $content .= PHP_EOL;
        $content .= 'END: ' . $title;
        file_put_contents($file, $content, FILE_APPEND);
    }

    public function getDynamicEnvironmentArray(): array
    {
        return $this->dynamic_environment_array;
    }

    /**
     * @param array $client
     * @param array $arr
     * @param $params
     * @return mixed
     */
    private function createPteroUser(array $client, $params): mixed
    {
        $arr = [
            'username' => $client['username'],
            'email' => $client['email'],
            'first_name' => $client['firstname'],
            'last_name' => $client['lastname'],
            'external_id' => (string)$client['id'],
        ];
        if (isset($client['password'])) {
            $arr['password'] = $client['password'];
        }
        return pteroSyncApplicationApi($params, 'users', $arr, 'POST');
    }
}

function pteroSyncLog(string $action, string $string, array $array)
{
    logModuleCall("PteroSync-WHMCS", $action, $string, $array);
}

function pteroSyncGetHostname(array $params)
{

    $hostname = $params['serverhostname'];

    if ($hostname === '') throw new Exception('Could not find the panel\'s hostname - did you configure server group for the product?');
    // For whatever reason, WHMCS converts some characters of the hostname to their literal meanings (- => dash, etc) in some cases
    foreach ([
                 'DOT' => '.',
                 'DASH' => '-',
             ] as $from => $to) {
        $hostname = str_replace($from, $to, $hostname);
    }
    if (ip2long($hostname) !== false) $hostname = 'http://' . $hostname;
    else $hostname = ($params['serversecure'] ? 'https://' : 'http://') . $hostname;
    return rtrim($hostname, '/');
}

function pteroSyncApiHandler(mixed $method, array $data, CurlHandle|false $curl, array $headers, mixed $dontLog, string $url): mixed
{
    if ($method === 'POST' || $method === 'PATCH') {
        $jsonData = json_encode($data);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $jsonData);
        $headers[] = "Content-Type: application/json";
        $headers[] = "Content-Length: " . strlen($jsonData);
    }

    curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

    $response = curl_exec($curl);
    $responseData = json_decode($response, true);
    $responseData['status_code'] = curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if ($responseData['status_code'] === 0 && !$dontLog) logModuleCall("PteroSync-WHMCS", "CURL ERROR", curl_error($curl), "");

    curl_close($curl);
    if (isset($data['password'])) {
        //let's unset that ?
        unset($data['password']);
    }
    if (!$dontLog) logModuleCall("PteroSync-WHMCS", $method . " - " . $url,
        isset($data) ? json_encode($data) : "",
        print_r($responseData, true));

    return $responseData;
}

/**
 * @param string $url
 * @param mixed $method
 * @return CurlHandle|false
 */
function getCurl_init(string $url, mixed $method): false|CurlHandle
{
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($curl, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
    curl_setopt($curl, CURLOPT_USERAGENT, PteroSyncInstance::get()->panelCurlConfig['user'] . "-WHMCS");
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, 1);
    curl_setopt($curl, CURLOPT_POSTREDIR, CURL_REDIR_POST_301);
    curl_setopt($curl, CURLOPT_TIMEOUT, 5);
    return $curl;
}

function pteroSyncApplicationApi(array $params, $endpoint, array $data = [], $method = "GET", $dontLog = false)
{
    $url = pteroSyncGetHostname($params) . '/api/application/' . $endpoint;

    $curl = getCurl_init($url, $method);

    $headers = [
        "Authorization: Bearer " . $params['serverpassword'],
        "Accept: " . PteroSyncInstance::get()->panelCurlConfig['accept'],
    ];

    return pteroSyncApiHandler($method, $data, $curl, $headers, $dontLog, $url);
}


function pteroSyncClientApi(array $params, $endPoint, array $data = [], $method = "GET", $dontLog = false)
{
    $url = pteroSyncGetHostname($params) . '/api/client/' . $endPoint;
    $curl = getCurl_init($url, $method);

    $headers = [
        "Authorization: Bearer " . $params['serveraccesshash'],
        "Accept: " . PteroSyncInstance::get()->panelCurlConfig['accept'],
    ];

    return pteroSyncApiHandler($method, $data, $curl, $headers, $dontLog, $url);
}

function pteroSyncComputeTotalDiskMb(int $baseDiskMb, array $addonAmounts, bool $asGb): int
{
    // 0 (or less) means unlimited in Pterodactyl; addons must not change that.
    if ($baseDiskMb <= 0) {
        return $baseDiskMb;
    }

    $extra = 0;
    foreach ($addonAmounts as $amount) {
        if (!is_numeric($amount) || $amount <= 0) {
            continue;
        }
        $extra += $asGb ? pteroSyncConvertToMB($amount) : $amount;
    }

    return (int)round($baseDiskMb + $extra);
}

function pteroSyncConfigOptionNumber(string $key): ?int
{
    $position = array_search($key, pterosync_ConfigKeys(), true);
    return $position === false ? null : $position + 1;
}

/**
 * Returns the disk amount (in the configured unit) if the addon is a disk addon
 * (disk > 0 and both nest_id and egg_id empty), otherwise null.
 *
 * $addonInstanceId is a tblhostingaddons.id (the purchased instance, i.e. WHMCS $params['addonId']),
 * NOT a tbladdons.id. It is resolved to the addon definition id (tblhostingaddons.addonid) here.
 *
 * NOTE: the addon module settings schema (tblmodule_configuration, entity_type 'addon')
 * is UNVERIFIED. All addon settings access lives here so the source can be swapped in one place.
 */
function pteroSyncGetDiskAddonAmount(int $addonInstanceId): ?float
{
    $definitionId = Capsule::table('tblhostingaddons')->where('id', $addonInstanceId)->value('addonid');
    if ($definitionId === null || (int)$definitionId <= 0) {
        return null;
    }

    $numbers = [];
    foreach (['disk', 'nest_id', 'egg_id'] as $key) {
        $numbers[$key] = pteroSyncConfigOptionNumber($key);
    }

    $rows = Capsule::table('tblmodule_configuration')
        ->where('entity_type', 'addon')
        ->where('entity_id', (int)$definitionId)
        ->whereIn('setting_name', array_map(fn($n) => 'configoption' . $n, $numbers))
        ->pluck('value', 'setting_name');

    $get = function ($key) use ($rows, $numbers) {
        $value = $rows['configoption' . $numbers[$key]] ?? '';
        return is_string($value) ? trim($value) : $value;
    };

    $disk = $get('disk');
    if (!is_numeric($disk) || (float)$disk <= 0) {
        return null;
    }
    if ($get('nest_id') !== '' && $get('nest_id') !== null) {
        return null;
    }
    if ($get('egg_id') !== '' && $get('egg_id') !== null) {
        return null;
    }

    return (float)$disk;
}

function pteroSyncGetActiveDiskAddonAmounts(int $serviceId, array $excludeAddonIds = [], array $includeAddonIds = []): array
{
    $excludeAddonIds = array_map('intval', $excludeAddonIds);
    $includeAddonIds = array_map('intval', $includeAddonIds);

    $addonIds = Capsule::table('tblhostingaddons')
        ->where('hostingid', $serviceId)
        ->where(function ($query) use ($includeAddonIds) {
            $query->where('status', 'Active');
            if (!empty($includeAddonIds)) {
                $query->orWhereIn('id', $includeAddonIds);
            }
        })
        ->pluck('id');

    $amounts = [];
    foreach ($addonIds as $addonId) {
        $addonId = (int)$addonId;
        if (in_array($addonId, $excludeAddonIds, true)) {
            continue;
        }
        $amount = pteroSyncGetDiskAddonAmount($addonId);
        if ($amount !== null) {
            $amounts[] = $amount;
        }
    }

    return $amounts;
}

function pteroSyncGetServiceBaseDiskMb(int $serviceId): int
{
    $disk = null;

    // 1. Configurable option named "disk" on the service (same precedence as pteroSyncGetOption).
    $option = Capsule::table('tblhostingconfigoptions as hco')
        ->join('tblproductconfigoptions as pco', 'pco.id', '=', 'hco.configid')
        ->leftJoin('tblproductconfigoptionssub as sub', 'sub.id', '=', 'hco.optionid')
        ->where('hco.relid', $serviceId)
        ->where(function ($query) {
            $query->where('pco.optionname', 'disk')->orWhere('pco.optionname', 'like', 'disk|%');
        })
        ->select('pco.optiontype', 'hco.qty', 'sub.optionname as sub_name')
        ->first();

    if ($option) {
        // Quantity options (type 4) store the value in qty, others in the selected sub option name.
        $raw = (int)$option->optiontype === 4 ? $option->qty : explode('|', (string)$option->sub_name)[0];
        $raw = trim((string)$raw);
        if ($raw !== '') {
            $disk = $raw;
        }
    }

    // 2. Custom field named "disk" on the service.
    if ($disk === null) {
        $custom = Capsule::table('tblcustomfieldsvalues as cfv')
            ->join('tblcustomfields as cf', 'cf.id', '=', 'cfv.fieldid')
            ->where('cfv.relid', $serviceId)
            ->where('cf.type', 'product')
            ->where(function ($query) {
                $query->where('cf.fieldname', 'disk')->orWhere('cf.fieldname', 'like', 'disk|%');
            })
            ->value('cfv.value');
        if ($custom !== null && trim((string)$custom) !== '') {
            $disk = trim((string)$custom);
        }
    }

    // 3. Product module setting.
    if ($disk === null) {
        $number = pteroSyncConfigOptionNumber('disk');
        $value = Capsule::table('tblhosting as h')
            ->join('tblproducts as p', 'p.id', '=', 'h.packageid')
            ->where('h.id', $serviceId)
            ->value('p.configoption' . $number);
        if ($value !== null && trim((string)$value) !== '') {
            $disk = trim((string)$value);
        }
    }

    $disk = (int)$disk;
    if (PteroSyncInstance::get()->disk_as_gb) {
        $disk = (int)pteroSyncConvertToMB($disk);
    }

    return $disk;
}

function pteroSyncGetMemorySwapAndDisk($params)
{

    $memory = pteroSyncGetOption($params, 'memory');
    if (!is_numeric($memory) && ($memory != '0' && $memory != '')) {
        throw new Exception('Invalid memory value provided. Please enter a valid integer. For example: 1, 2, 3, etc. Don\'t forgot to check your Configuration Options also.');
    }
    if (PteroSyncInstance::get()->memory_as_gb) {
        $memory = pteroSyncConvertToMB($memory);
    }

    $swap = (int)pteroSyncGetOption($params, 'swap');
    if (!is_numeric($swap) && ($swap != '0' && $swap != '')) {
        throw new Exception('Invalid swap value provided. Please enter a valid integer. For example: 1, 2, 3, etc. Don\'t forgot to check your Configuration Options also.');
    }

    if (PteroSyncInstance::get()->swap_as_gb) {
        $swap = pteroSyncConvertToMB($swap);
    }

    $disk = (int)pteroSyncGetOption($params, 'disk');
    if (!is_numeric($disk) && ($disk != '0' && $disk != '')) {
        throw new Exception('Invalid disk value provided. Please enter a valid integer. For example: 1, 2, 3, etc. Don\'t forgot to check your Configuration Options also.');
    }
    if (PteroSyncInstance::get()->disk_as_gb) {
        $disk = pteroSyncConvertToMB($disk);
    }

    return [$memory, $swap, $disk];
}

function pteroSyncGetServer(array $params, $raw = false, $include = false)
{
    if ($include) {
        $include = '?include=' . $include;
    }
    $serverResult = pteroSyncApplicationApi($params, 'servers/external/' . $params['serviceid'] . $include, [], 'GET', true);

    if ($serverResult['status_code'] === 200) {
        if ($raw) return $serverResult['attributes'];
        else return $serverResult['attributes']['id'];
    } else if ($serverResult['status_code'] === 500) {
        throw new Exception('Failed to get server, panel errored. Check panel logs for more info.');
    }
    return false;
}

function pteroSyncSetServerDiskMb(array $params, array $serverData, int $diskMb): void
{
    $limits = $serverData['limits'] ?? [];
    $featureLimits = $serverData['feature_limits'] ?? [];

    // Only PATCH the build; never touch /startup so customer-set variables survive.
    $updateData = [
        'allocation' => $serverData['allocation'],
        'memory' => (int)($limits['memory'] ?? 0),
        'swap' => (int)($limits['swap'] ?? 0),
        'io' => (int)($limits['io'] ?? 500),
        'cpu' => (int)($limits['cpu'] ?? 0),
        'disk' => $diskMb,
        'threads' => $limits['threads'] ?? null,
        'oom_disabled' => (bool)($limits['oom_disabled'] ?? false),
        'feature_limits' => $featureLimits,
    ];

    $result = pteroSyncApplicationApi($params, 'servers/' . $serverData['id'] . '/build', $updateData, 'PATCH');
    if ($result['status_code'] !== 200) {
        throw new Exception('Failed to update disk of the server, received error code: ' . $result['status_code'] . '. Enable module debug log for more info.');
    }
}

function pteroSyncApplyDiskAddon(array $params, int $parentServiceId, array $excludeAddonIds, array $includeAddonIds): string
{
    try {
        $params['serviceid'] = $parentServiceId;

        $serverData = pteroSyncGetServer($params, true);
        if (!$serverData) {
            if (empty($includeAddonIds)) {
                // Suspend/Terminate path: parent already gone, nothing left to shrink.
                logModuleCall("PteroSync-WHMCS", 'DISK ADDON RECOMPUTE SKIPPED', json_encode([
                    'service_id' => $parentServiceId,
                    'reason' => 'parent server does not exist',
                ]), '');
                return 'success';
            }
            return 'Parent server is not provisioned yet; retry once the main service is active.';
        }

        $baseMb = pteroSyncGetServiceBaseDiskMb($parentServiceId);
        $amounts = pteroSyncGetActiveDiskAddonAmounts($parentServiceId, $excludeAddonIds, $includeAddonIds);
        $total = pteroSyncComputeTotalDiskMb($baseMb, $amounts, (bool)PteroSyncInstance::get()->disk_as_gb);

        logModuleCall("PteroSync-WHMCS", 'DISK ADDON RECOMPUTE', json_encode([
            'service_id' => $parentServiceId,
            'base_disk_mb' => $baseMb,
            'addon_amounts' => $amounts,
            'total_disk_mb' => $total,
        ]), '');

        pteroSyncSetServerDiskMb($params, $serverData, $total);
    } catch (Exception $err) {
        return $err->getMessage();
    }

    return 'success';
}

function pteroSyncGetServerVariables(array $params, $serverId)
{
    $data = pteroSyncClientApi($params, 'servers/' . $serverId . '/startup', [], 'GET', true);
    if ($data['status_code'] === 200) {
        return [$data['data'], $data['meta']];
    } else if ($data['status_code'] === 500) {
        throw new Exception('Failed to get server, panel errored. Check panel logs for more info.');
    }
    return false;
}

function pteroSyncGetClientServer($params, $serverId)
{
    $serverResult = pteroSyncClientApi($params, 'servers/' . $serverId . '?include=subusers', [], 'GET', true);

    if ($serverResult['status_code'] === 200) {
        return $serverResult['attributes'];
    } else if ($serverResult['status_code'] === 500) {
        throw new Exception('Failed to get server, panel errored. Check panel logs for more info.');
    }
    return false;
}

function pteroSyncGenerateUsername($length = 8)
{
    $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $charactersLength = strlen($characters);
    $randomString = '';
    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[random_int(0, $charactersLength - 1)];
    }
    return $randomString;
}

function pteroSyncConvertToMB($input)
{
    if ($input == 0 || $input == '') return $input;
    return $input * 1024;
}

function pteroSyncGetNodeAllocations($params, $serverNode)
{

    $node = [];
    $allocations = [];
    $nodes = pteroSyncApplicationApi($params, 'nodes?include=allocations');
    if ($nodes) {
        foreach ($nodes['data'] as $nodeData) {
            $node = $nodeData['attributes'];
            if ($node['id'] == $serverNode) {
                $allocations = $node['relationships']['allocations']['data'];
                break;
            }
        }
    }
    if (!$allocations){
        throw new Exception('Cannot find any ports for node with id '.$serverNode .' please ensure you have created ports for that node.');
    }
    PteroSyncInstance::get()->node_allocations = $allocations;
    PteroSyncInstance::get()->node = $node;
}

function pteroSync_calculatePortRange($serverPortRange, $offset)
{
    // Extract the start and end of the SERVER_PORT range
    [$start, $end] = explode('-', $serverPortRange);

    // Calculate new start and end by adding the offset
    $newStart = ($start + $offset);
    $newEnd = $end + $offset;

    // Return the new range as a string
    return $newStart . '-' . $newEnd;
}

function pteroSyncMakeIParray()
{
    $ips = [];
    if (PteroSyncInstance::get()->dedicated_ip) {
        $serverIp = PteroSyncInstance::get()->server_ip;
        $ipsToRemove = [];

        foreach (PteroSyncInstance::get()->node_allocations as $allocation) {
            $attr = $allocation['attributes'];
            if ($attr['assigned'] == 1 && $serverIp != $attr['ip']) {
                $ipsToRemove[] = $attr['ip'];
            }
        }

        $allocations = array_filter(PteroSyncInstance::get()->node_allocations, function ($allocation) use ($ipsToRemove) {
            return !in_array($allocation['attributes']['ip'], $ipsToRemove);
        });

        PteroSyncInstance::get()->node_allocations = array_values($allocations);
    }

    foreach (PteroSyncInstance::get()->node_allocations as $allocation) {
        $attr = $allocation['attributes'];
        $ip = $attr['ip'];
        $ips[$ip][] = [
            'port' => $attr['port'],
            'assigned' => $attr['assigned'],
            'id' => $attr['id']
        ];
    }

    // Sort ports in ascending order for each IP
    foreach ($ips as &$ports) {
        usort($ports, function ($a, $b) {
            return $a['port'] <=> $b['port'];
        });
    }

    return $ips;
}


function pteroSyncProcessAllocations($eggData, $ports)
{
    $variables = [];
    foreach ($eggData['attributes']['relationships']['variables']['data'] as $val) {
        $attr = $val['attributes'];
        $var = $attr['env_variable'];
        if (isset($ports[$var])) {
            $variables[$var] = $ports[$var];
        }
    }

//    if (PteroSyncInstance::get()->server_port_offset > 0) {
//        $offset = PteroSyncInstance::get()->server_port + PteroSyncInstance::get()->server_port_offset;
//        $variables = array_merge(['SERVER_PORT_OFFSET' => $offset . '-' . $offset], $variables);
//    }

    if (isset($ports['EXTRA_ALLOCATION'])) {
        $extra = $ports['EXTRA_ALLOCATION'];
        $parts = explode(":", $extra);

        if (count($parts) > 1) {
            $times = end($parts);
            $lastColonPos = strrpos($extra, ':');
            if ($lastColonPos !== false) {
                $modifiedString = substr($extra, 0, $lastColonPos);
            } else {
                $modifiedString = $extra;
            }
        } else {
            $times = 1;
            $modifiedString = $extra;
        }
        for ($i = 0; $i < $times; $i++) {
            $variables['EXTRA_ALLOCATION' . $i] = $modifiedString;
        }
    }
    PteroSyncInstance::get()->variables = $variables;
}

function pteroSyncfindFreePortsForVariables($ips_data, &$variables)
{
    foreach ($ips_data as $ip => $ports) {
        $allocatedPorts = []; // Track allocated ports per IP
        $freePorts = [];
        $foundAll = true;

        foreach ($variables as $var => $range) {
            list($start, $end) = explode('-', $range);
            $start = (int) $start;
            $end = (int) $end;
            $foundPort = false;

            foreach ($ports as $port) {
                if ($port['assigned'] == 1) continue; // Skip assigned ports

                if (!isset($allocatedPorts[$port['id']]) && $port['port'] >= $start && $port['port'] <= $end) {
                    $port['ip'] = $ip;
                    $freePorts[$var] = $port;
                    $allocatedPorts[$port['id']] = $port['port'];
                    $foundPort = true;


//                    if ($var === 'SERVER_PORT' && !isset($variables['SERVER_PORT_OFFSET']) && PteroSyncInstance::get()->server_port_offset > 0) {
//                        $offsetValue = $port['port'] + PteroSyncInstance::get()->server_port_offset;
//
//                        PteroSyncInstance::get()->addFileLog([
//                            'offset' => $offsetValue,
//                            'port' => $port['port']
//                        ], 'New server port found!');
//
//                        // Find a matching offset port in the available ports
//                        foreach ($ports as $offsetPort) {
//                            if ($offsetPort['port'] == $offsetValue && !$offsetPort['assigned']) {
//                                $offsetPort['ip'] = $ip;
//                                $freePorts['SERVER_PORT_OFFSET'] = $offsetPort;
//                                break;
//                            }
//                        }
//                    }

                    break; // Stop searching once a valid port is found for this variable
                }
            }

            if (!$foundPort) {
                $foundAll = false;
                break;
            }
        }

        if ($foundAll) {
            return $freePorts;
        }
    }

    return [];
}

function pteroSyncfindFreePortsForAllVariablesOnIP($ports, $variables, $_SERVER_IP)
{
    $freePorts = [];
    $foundAll = true;

    $allocatedPorts = []; // Store allocated ports

    foreach ($variables as $var => $range) {
        list($start, $end) = explode('-', $range);
        $foundPort = false;

        foreach ($ports as $port) {
            if ($port['assigned'] == 1) continue;
            if (!isset($allocatedPorts[$port['id']])) {
                if ($port['port'] >= $start && $port['port'] <= $end) {
                    $port['ip'] = $_SERVER_IP;
                    $freePorts[$var] = $port;
                    $allocatedPorts[$port['id']] = $port['port']; // Store allocated port to prevent reuse
                    $foundPort = true;
                    break;
                }
            }


        }

        if (!$foundPort) {
            $foundAll = false;
            break;
        }
    }

    if ($foundAll) {
        return $freePorts;
    } else {
        return [];
    }
}

function pteroSyncSetServerPortVariables(&$variables, $serverPort, $ips, $isRange = false)
{
    $serverPortValue = $isRange ? $serverPort : $serverPort . '-' . $serverPort;
    $serverPortArray = ['SERVER_PORT' => $serverPortValue];
    $serverPortOffsetArray = [];
//    if (isset($variables['SERVER_PORT_OFFSET'])) {
//        unset($variables['SERVER_PORT_OFFSET']);
//        if (!$isRange) {
//            $offset = $serverPort + PteroSyncInstance::get()->server_port_offset;
//            $serverPortOffsetArray = ['SERVER_PORT_OFFSET' => $offset . '-' . $offset];
//        }
//    }
    $variables = array_merge($serverPortArray, $serverPortOffsetArray, $variables);
    return pteroSyncfindFreePortsForVariables($ips, $variables);
}

function pteroSyncfindPorts($ports, $ips)
{

    $_SERVER_IP = PteroSyncInstance::get()->server_ip;
    $_SERVER_PORT = PteroSyncInstance::get()->server_port;
    $variables = PteroSyncInstance::get()->variables;
    //check if we need server port offset
    //if so we add it here

//    if (PteroSyncInstance::get()->server_port_offset > 0) {
//        $offset = $_SERVER_PORT + PteroSyncInstance::get()->server_port_offset;
//        $variables = array_merge(['SERVER_PORT_OFFSET' => $offset . '-' . $offset], $variables);
//    }

//    //first we are checking for possible ips for the given IP.
//    $foundPorts = pteroSyncfindFreePortsForAllVariablesOnIP($ips[$_SERVER_IP], $variables, $_SERVER_IP);
//    //if we can't find that we are trying to find ip with the same port that is given by pterodactyl panel.
//    if (!$foundPorts) {
//        $foundPorts = pteroSyncSetServerPortVariables($variables, $_SERVER_PORT, $ips);
//    }


    //if not we are trying to find any ip in the server port range.
    $foundPorts = pteroSyncSetServerPortVariables($variables, $ports['SERVER_PORT'], $ips, true);


    PteroSyncInstance::get()->addFileLog([
        'foundedPorts' => json_encode($foundPorts),
        'variables' => json_encode($variables),
        'ports' => json_encode($ports),
        'ips' => json_encode($ips),
        'server_port' => $_SERVER_PORT,
        'server_ip' => $_SERVER_IP,
        'server_ip_ports' => json_encode($ips[$_SERVER_IP] ?? [])
    ], 'Founding ports finish');
    return $foundPorts;
}

function pteroSyncGetCustomFieldId($params)
{
    $customFieldExists = Capsule::table('tblcustomfields')
        ->where('relid', $params['packageid'])
        ->where('fieldname', 'UUID (Server ID)')
        ->where('type', 'product')
        ->first();
    if ($customFieldExists) {
        $customFieldId = $customFieldExists->id;
    }
    if (!$customFieldExists) {
        Capsule::table('tblcustomfields')->insert([
            'type' => 'product',
            'relid' => $params['packageid'],
            'fieldname' => 'UUID (Server ID)',
            'fieldtype' => 'text',
            'adminonly' => 'on'
        ]);
        $customFieldId = Capsule::getPdo()->lastInsertId();
    }
    return $customFieldId;
}

function pteroSyncUpdateCustomField($params, $customFieldId, $serverId)
{
    Capsule::table('tblcustomfieldsvalues')
        ->updateOrInsert(
            ['fieldid' => $customFieldId, 'relid' => $params['serviceid']],
            ['value' => $serverId]
        );
}

function pteroSyncReturnJson($data, $code = 200)
{
    header(sprintf('HTTP/%s %s', '1.1', $code), true, $code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

function pteroSyncreturnJsonMessage($message, $code = 200)
{
    global $_LANG;
    pteroSyncReturnJson([
        'message' => $_LANG[$message] ?? $message
    ], $code);
}

function pteroSyncStartServer($params, $serverData, $serverState)
{
    $serverId = $serverData['identifier'];

    if ($serverState == 'running' || $serverState == 'starting') {
        pteroSyncreturnJsonMessage('SERVER_RESTARTED', 200);
    }
    $endpoint = 'servers/' . $serverId . '/power';
    $power = pteroSyncClientApi($params, $endpoint, [
        'signal' => 'start'
    ], 'POST');

    if ($power['status_code'] == 204) {
        pteroSyncReturnJson([
            'state' => 'starting'
        ], 200);
    }
    pteroSyncreturnJsonMessage('SERVER_COULD_NOT_START', 400);
    die();
}

function pteroSyncRestartServer($params, $serverData, $serverState)
{
    $serverId = $serverData['identifier'];

    if ($serverState == 'starting') {
        pteroSyncreturnJsonMessage('SERVER_RESTARTED', 200);
    }
    $endpoint = 'servers/' . $serverId . '/power';
    $power = pteroSyncClientApi($params, $endpoint, [
        'signal' => 'restart'
    ], 'POST');
    if ($power['status_code'] == 204) {
        pteroSyncReturnJson([
            'state' => 'starting'
        ], 200);
    }
    pteroSyncreturnJsonMessage('SERVER_COULD_NOT_RESTART', 400);
    die();
}

function pteroSyncStopServer($params, $serverData, $serverState)
{
    $serverId = $serverData['identifier'];

    if ($serverState == 'offline' || $serverState == 'stopping') {
        pteroSyncreturnJsonMessage('SERVER_STOPPED', 200);
    }
    $endpoint = 'servers/' . $serverId . '/power';
    $power = pteroSyncClientApi($params, $endpoint, [
        'signal' => 'stop'
    ], 'POST');
    if ($power['status_code'] == 204) {
        pteroSyncReturnJson([
            'state' => 'stopping'
        ], 200);
    }
    pteroSyncreturnJsonMessage('SERVER_COULD_NOT_STOP', 400);
    die();
}

function pteroSyncKillServer($params, $serverData, $serverState)
{
    $serverId = $serverData['identifier'];

    if ($serverState == 'offline' || $serverState == 'stopping') {
        pteroSyncreturnJsonMessage('SERVER_STOPPED', 200);
    }
    $endpoint = 'servers/' . $serverId . '/power';
    $power = pteroSyncClientApi($params, $endpoint, [
        'signal' => 'kill'
    ], 'POST');
    if ($power['status_code'] == 204) {
        pteroSyncReturnJson([
            'state' => 'stopping'
        ], 200);
    }
    pteroSyncreturnJsonMessage('SERVER_COULD_NOT_STOP', 400);
    die();
}

function pteroSyncServerState($params, $serverData, $serverState)
{
    $serverId = $serverData['identifier'];

    pteroSyncReturnJson([
        'state' => $serverState
    ], 200);
}

function pteroSyncSaveServerVariables($params, $serverData, $serverState)
{

    global $_LANG;

    if (!$params['allowSettingsEdit']) {
        pteroSyncReturnJson([
            'message' => $_LANG['SERVER_SETTINGS_EDIT_NOT_ALLOWED']
        ], 400);
    }

    $serverId = $serverData['id'];
    $environment = $serverData['container']['environment'];
    $data = array_merge($environment, $_POST);

    $result = pteroSyncApplicationApi($params, 'servers/' . $serverId . '/startup', [
        'startup' => $serverData['container']['environment']['STARTUP'],
        'egg' => $serverData['egg'],
        'image' => $serverData['container']['image'],
        'environment' => $data,
        'skip_scripts' => false,
    ], 'PATCH');
    if ($result['status_code'] == 200) {
        pteroSyncReturnJson([
            'message' => $_LANG['changessavedsuccessfully']
        ], 200);
    }

    $errors = [
        'errors' => [],
        'message' => $_LANG['genericerror']['title']
    ];
    if (isset($result['errors'])) {
        foreach ($result['errors'] as $error) {
            $errors['errors'][] = [
                'input' => str_replace('environment.', '', $error['meta']['source_field']),
                'message' => $error['detail']
            ];
        }
    }
    pteroSyncReturnJson($errors, 400);
}

function pteroSyncChangePanelPassword($params, $serverData, $serverState)
{
    global $_LANG;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        pteroSyncreturnJsonMessage('PANEL_PASSWORD_CHANGE_NOT_ALLOWED', 405);
    }

    if (PteroSyncInstance::get()->enable_client_area_password_changer !== true) {
        pteroSyncreturnJsonMessage('PANEL_PASSWORD_CHANGE_NOT_ALLOWED', 403);
    }

    $password = (string)($_POST['panel_password'] ?? '');
    $confirm = (string)($_POST['panel_password_confirm'] ?? '');

    $errors = [];
    if (strlen($password) < 8) {
        $errors[] = ['input' => 'panel_password', 'message' => $_LANG['PANEL_PASSWORD_TOO_SHORT']];
    }
    if ($password !== $confirm) {
        $errors[] = ['input' => 'panel_password_confirm', 'message' => $_LANG['PANEL_PASSWORD_MISMATCH']];
    }
    if ($errors) {
        pteroSyncReturnJson([
            'errors' => $errors,
            'message' => $_LANG['PANEL_PASSWORD_CHANGE_FAILED'],
        ], 422);
    }

    // Always change the password of the user that owns this server.
    $userId = $serverData['user'] ?? 0;
    $userResult = pteroSyncApplicationApi($params, 'users/' . $userId, []);
    if ($userResult['status_code'] !== 200) {
        pteroSyncreturnJsonMessage('PANEL_PASSWORD_CHANGE_FAILED', 400);
    }

    $updateResult = pteroSyncApplicationApi($params, 'users/' . $userResult['attributes']['id'], [
        'username' => $userResult['attributes']['username'],
        'email' => $userResult['attributes']['email'],
        'first_name' => $userResult['attributes']['first_name'],
        'last_name' => $userResult['attributes']['last_name'],
        'password' => $password,
    ], 'PATCH');

    if ($updateResult['status_code'] !== 200) {
        $response = [
            'errors' => [],
            'message' => $_LANG['PANEL_PASSWORD_CHANGE_FAILED'],
        ];
        if (isset($updateResult['errors']) && is_array($updateResult['errors'])) {
            foreach ($updateResult['errors'] as $error) {
                $response['errors'][] = [
                    'input' => 'panel_password',
                    'message' => $error['detail'] ?? $_LANG['PANEL_PASSWORD_CHANGE_FAILED'],
                ];
            }
        }
        pteroSyncReturnJson($response, 400);
    }

    // The panel password changed, so the credentials WHMCS stored for this service are stale.
    Capsule::table('tblhosting')->where('id', $params['serviceid'])->update([
        'username' => '',
        'password' => '',
    ]);

    pteroSyncreturnJsonMessage('PANEL_PASSWORD_CHANGED', 200);
}

function pteroSyncSaveServerStartup($params, $serverData, $serverState)
{

}

function pteroSyncGenerateServerStatusArray($server, $serverStatusType)
{

    $environment = $server['container']['environment'];
    $useQueryPort = isset($environment['QUERY_PORT']);
    $serverAllocations = $server['relationships']['allocations']['data'];

    pteroSync_getServerIPAndPort($serverAllocations, $server['allocation']);
    $address = PteroSyncInstance::get()->server_ip;
    if (!PteroSyncInstance::get()->show_server_information || $serverStatusType === "off") {
        return [false, $address, false];
    }

    if (PteroSyncInstance::get()->server_alias_ip !== false) {
        $address = PteroSyncInstance::get()->server_alias_ip;
    }

    $queryPort = PteroSyncInstance::get()->server_port;
    if ($useQueryPort) {
        $queryPort = $environment['QUERY_PORT'];
    }

    if (!in_array($serverStatusType, ['egg', 'nest'])) {
        $serverStatusType = 'nest';
    }

    $name = strtolower($server['relationships'][$serverStatusType]['attributes']['name']);
    $name = explode(' ', $name);
    $game = $name[0] ?? false;
    if (isset($name[1]) && $name[1] != 'servers') {
        $game .= ' ' . $name[1];
    }
    $gameEngine = match ($game) {
        'minecraft' => 'minecraft',
        'samp' => 'samp',
        'mta' => 'mta',
        'fivem' => 'fivem',
        'palworld' => 'palworld',
        'arma 3', 'arma3' => 'arma3',
        default => 'source'
    };
    return [$gameEngine, $address, $queryPort];
}

function pteroSync_updateServerDomain($params)
{
    try {
        $serverIp = PteroSyncInstance::get()->server_ip;
        $serverPort = PteroSyncInstance::get()->server_port;
        if (PteroSyncInstance::get()->server_alias_ip !== false) {
            $serverIp = PteroSyncInstance::get()->server_alias_ip;
        }
        Capsule::table('tblhosting')
            ->where('id', $params['serviceid'])
            ->where('userid', $params['userid'])
            ->update(array('domain' => $serverIp . ":" . $serverPort));
    } catch (Exception $e) {
        return $e->getMessage() . "<br />" . $e->getTraceAsString();
    }
}

function pteroSync_getServerIPAndPort($allocations, $allocation)
{

    foreach ($allocations as $allocationData) {
        if ($allocationData['attributes']['id'] == $allocation) {
            PteroSyncInstance::get()->server_ip = $allocationData['attributes']['ip'];
            if (PteroSyncInstance::get()->use_alias_ip && $allocationData['attributes']['alias'] != '') {
                PteroSyncInstance::get()->server_alias_ip = $allocationData['attributes']['alias'];
            }
            PteroSyncInstance::get()->server_port = $allocationData['attributes']['port'];
            break;
        }
    }
}

function pterosync_validateThreads($threads)
{
    //same validation from Pterodactyl panel
    //app\Models\Server.php
    $pattern = '/^[0-9-,]+$/';
    if (preg_match($pattern, $threads)) {
        return $threads;
    }
    return null;
}
