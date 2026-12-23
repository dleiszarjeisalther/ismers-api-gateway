<?php
declare(strict_types=1);

$domain = getenv('SUBSYSTEM_BASE_DOMAIN') ?: 'greatsolomonmpservices.com';
$hosts = [
    'core1' => ['enabled' => false, 'requires_owner_security' => true],
    'core2' => ['enabled' => false, 'requires_owner_security' => true],
    'edcb' => ['enabled' => false, 'requires_owner_security' => true],
    'core4' => ['enabled' => false, 'requires_owner_security' => true],
    'fm' => ['enabled' => false, 'requires_owner_security' => true],
    'scim' => ['enabled' => false, 'requires_owner_security' => true],
    'ftm' => ['enabled' => false, 'requires_owner_security' => true],
    'fam' => ['enabled' => false, 'requires_owner_security' => true],
    'bias' => ['enabled' => true, 'requires_owner_security' => false],
    'crm' => ['enabled' => false, 'requires_owner_security' => true],
];

foreach ($hosts as $name => &$config) {
    $config['host'] = $name . '.' . $domain;
    $baseUrlVariable = strtoupper($name) . '_API_BASE_URL';
    $config['base_url'] = rtrim((string) (getenv($baseUrlVariable) ?: 'https://' . $config['host']), '/');
}
unset($config);

return $hosts;
