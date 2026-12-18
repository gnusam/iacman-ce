<?php

namespace Tests\Unit;

use IacMan\Support\RawRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Both directions: no secret survives, whatever it hides in, and the inventory data of a
 * provider payload stays readable. Token shapes are assembled here so that no file of the
 * repository holds a string that looks like a live credential.
 */
class RawRedactorTest extends TestCase
{
    private const CANARY = 'hunter2-canary';

    /**
     * Payloads in which the canary must disappear.
     *
     * @return array<string, array{array<array-key, mixed>}>
     */
    public static function leaks(): array
    {
        $c = self::CANARY;
        $login = "user:{$c}";
        $env = "APP_NAME=site\nDB_PASSWORD={$c}\nDB_HOST=db";
        $compose = "services:\n  web:\n    image: nginx:1.27\n    environment:\n      stripe: {$c}\n";
        $pem = self::pem('BEGIN')."\n{$c}\n".self::pem('END');

        return [
            // Entries named after a secret
            'camel case key' => [['a' => ['apiToken' => $c, 'userData' => $c, 'sshKey' => $c, 'dbPwd' => $c]]],
            'other sensitive keys' => [['webhookUrl' => $c, 'cookie' => $c, 'dsn' => $c, 'connection_string' => $c, 'buildArgs' => $c, 'cloudInit' => $c, 'otp' => $c]],
            'variables map' => [['variables' => ['stripe' => $c]]],
            'environment map under a neutral key' => [['config' => ['DB_HOST' => 'db', 'STRIPE' => $c]]],
            'secret used as a key' => [['registries' => ["https://{$login}@registry.example.com" => ['id' => 1]]]],
            'labels and tags typed by hand' => [['labels' => ['root_pw' => $c, 'db-pw' => $c, 'MDP' => $c], 'tags' => ["pw:{$c}", "mdp: {$c}", "PW={$c}"]]],

            // Name/value pairs
            'pair name value' => [['list' => [['name' => 'DB_PASSWORD', 'value' => $c]]]],
            'pair key value' => [['list' => [['key' => 'DB_PASSWORD', 'value' => $c]]]],
            'pair in title case' => [['list' => [['Name' => 'DB_PASSWORD', 'Value' => $c]]]],
            'pair with a lowercase name' => [['list' => [['name' => 'stripe', 'value' => $c]]]],
            'pair with a neutral uppercase name' => [['list' => [['key' => 'STRIPE', 'value' => $c]]]],
            'pair with other slot names' => [['list' => [['variable' => 'DB_PASSWORD', 'val' => $c], ['k' => 'DB_PASSWORD', 'v' => $c], ['field' => 'password', 'content' => $c]]]],
            'pair with a default value' => [['list' => [['name' => 'x', 'default_value' => $c], ['name' => 'x', 'defaultValue' => $c]]]],
            'pair with a nested value' => [['list' => [['name' => 'DB_PASSWORD', 'value' => ['plain' => $c]]]]],
            'pair described by its type' => [['type' => 'password', 'value' => $c]],
            'pair described by its path' => [['mounts' => [['filePath' => '/app/.env', 'content' => $c]]]],
            'pair without a known name slot' => [['list' => [['topic' => 'stripe', 'env_value' => $c], ['key' => ['a' => 1], 'value' => $c]]]],
            'pair of scalars' => [['args' => [['DB_PASSWORD', $c], ['Authorization', $c]]]],
            'secret in the name slot beside another name' => [['list' => [['name' => 'x', 'key' => $c, 'value' => 1]]]],
            'command as a list' => [['command' => ['redis-server', '--requirepass', $c, '--port', '6379']]],
            'credentials as a list' => [['command' => ['fetch', '-u', $login, 'https://api.example.com']]],

            // Blocks of text
            'env file' => [['settings' => $env]],
            'env file with windows line ends' => [['settings' => str_replace("\n", "\r\n", $env)]],
            'env file without a telling name' => [['settings' => "stripe={$c}\nother=1"]],
            'env file with quotes and export' => [['settings' => "export FOO=\"{$c}\nsecond line\"\n"]],
            'compose file' => [['composeFile' => $compose]],
            'compose file with a block scalar' => [['file' => "x:\n  password: |\n    {$c}\n"]],
            'kubernetes pair in yaml' => [['file' => "- name: stripe\n  value: {$c}"]],
            'single variable' => [['note' => "STRIPE={$c}", 'other' => "db_password = {$c}", 'list' => ["stripe={$c}"]]],
            'password in a sentence' => [['note' => 'the password is hunter2-canary7', 'other' => 'login u password hunter2-canary7']],
            'xml' => [['note' => "<password>{$c}</password>", 'other' => "<add name=\"stripe\" value=\"{$c}\"/>"]],
            'single yaml entry' => [['note' => "password: {$c}", 'other' => "SOME_VAR: {$c}", 'third' => "password:{$c}"]],
            'command line' => [['command' => "redis-server --requirepass {$c}"]],
            'command line with equal sign' => [['command' => "server --db-password={$c} --port 80"]],
            'command line with a glued password' => [['command' => "mysqldump -uroot -p{$c} app"]],
            'command line with user' => [['command' => "fetch -u {$login} https://api.example.com"]],
            'ado connection string' => [['note' => "Server=db.example.com;User Id=sa;Password={$c} with space;"]],

            // URLs
            'url with user and password' => [['repository' => "https://{$login}@git.example.com/app.git"]],
            'url with a token as user' => [['repository' => "https://{$c}@git.example.com/app.git"]],
            'url with a password only' => [['cache' => "redis://:{$c}@cache:6379/0"]],
            'url with a raw @ and / in the password' => [['link' => "postgres://u:a@b/{$c}@db:5432/app"]],
            'url inside a sentence' => [['note' => "clone https://{$login}@git.example.com/app.git first"]],
            'url with a sensitive parameter' => [['link' => "https://api.example.com/x?region=1&access_token={$c}&z=2"]],
            'url with a sensitive fragment' => [['link' => "https://app.example.com/cb#id_token={$c}"]],
            'url with a signature' => [['link' => "https://s3.example.com/a?X-Amz-Signature={$c}", 'sas' => "https://b.example.com/a?sig={$c}"]],
            'jdbc url' => [['link' => "jdbc:postgresql://db.example.com/app?user=a&password={$c}"]],
            'credentials without a scheme' => [['link' => "{$login}@tcp(db:3306)/app"]],
            'webhook url' => [['link' => "https://hooks.example.com/api/webhooks/12/{$c}"]],

            // Headers
            'authorization header' => [['headers' => ['Authorization' => "Bearer {$c}", 'X-Api-Key' => $c]]],
            'authorization header as text' => [['note' => "Authorization: Token {$c}"]],
            'authorization in a command' => [['note' => "fetch -H 'X-Auth-User: {$c}' https://api.example.com"]],
            'bearer alone' => [['header' => "Bearer {$c}"]],

            // PEM
            'pem key' => [['file' => $pem]],
            'pem key on one line' => [['file' => str_replace("\n", '\n', $pem)]],
            'pem key without its end' => [['file' => self::pem('BEGIN')." {$c}"]],

            // Nesting
            'json as a string' => [['payload' => json_encode(['id' => 1, 'db' => ['password' => $c]])]],
            'json twice as a string' => [['payload' => json_encode(json_encode(['list' => [['name' => 'DB_PASSWORD', 'value' => $c]]]))]],
            'pretty printed json' => [['payload' => json_encode(['a' => ['token' => $c]], JSON_PRETTY_PRINT)]],
            'env file inside json' => [['payload' => json_encode(['settings' => $env])]],
            'cut json' => [['payload' => '{"id": 1, "list": [{"name": "DB_PASSWORD", "value": "'.$c.'"']],
            'json inside a sentence' => [['note' => 'got {"password": "'.$c.'"}', 'other' => 'got {"name":"x","value":"'.$c.'"}']],
            'objects' => [['a' => (object) ['name' => 'x', 'inner' => (object) ['password' => $c]]]],
            'object with its own json' => [['a' => new class($c) implements \JsonSerializable
            {
                public function __construct(private readonly string $value) {}

                public function jsonSerialize(): array
                {
                    return ['token' => $this->value];
                }
            }]],
            'top level list' => [[['name' => 'DB_PASSWORD', 'value' => $c], "STRIPE={$c}"]],
            'deep nesting' => [['a' => [['b' => [['c' => [['d' => "https://{$login}@git.example.com"]]]]]]]],
            'invalid utf-8' => [['note' => "\xff\xfe password={$c}", 'b' => ["\xffname" => ['secret' => $c]]]],
        ];
    }

    private static function pem(string $edge): string
    {
        return "-----{$edge} RSA PRIVATE".' KEY-----';
    }

    /** @param  array<array-key, mixed>  $raw */
    #[DataProvider('leaks')]
    public function test_no_secret_survives(array $raw): void
    {
        $clean = RawRedactor::redact($raw);

        $this->assertStringNotContainsString(self::CANARY, (string) print_r($clean, true));
        $this->assertStringNotContainsString(self::CANARY, (string) json_encode($clean, JSON_INVALID_UTF8_SUBSTITUTE));
        $this->assertSame($clean, RawRedactor::redact($clean), 'redacting twice changes nothing');
    }

    /** @return array<string, array{string}> */
    public static function tokenShapes(): array
    {
        $letters = 'aB3dE6gH9jK2mN5pQ8sT1vW4yZ7';

        return [
            'jwt' => ['ey'.'J'.$letters.'.ey'.'J'.$letters.'.'.$letters],
            'payment key' => ['sk'.'_live_'.$letters],
            'forge token with an underscore' => ['gh'.'p_'.$letters],
            'forge token with a hyphen' => ['gl'.'pat-'.$letters],
            'cloud access key' => ['AK'.'IA'.'ABCDEFGH23456789'],
            'incoming hook' => ['https:'.'//hooks.'.'slack.com/services/T01/B02/abc'],
            'password hash' => ['admin:$'.'2y$10$'.$letters],
            'hexadecimal' => [str_repeat('0a1b2c3d', 5)],
            'letters and digits' => [strtolower($letters.$letters)],
            'base64 with symbols' => ['aB3/dE6+gH9/jK2+mN5/pQ8+sT1/vW4+yZ7/aB3='],
            'pem in base64' => [base64_encode(self::pem('BEGIN'))],
            'basic credentials' => ['Basic '.base64_encode('user:'.self::CANARY)],
        ];
    }

    #[DataProvider('tokenShapes')]
    public function test_a_token_is_recognised_by_its_shape_under_a_harmless_name(string $token): void
    {
        $this->assertSame(['note' => '***', 'list' => ['***']], RawRedactor::redact(['note' => $token, 'list' => [$token]]));
    }

    /**
     * What the six collectors receive, in the form of their public API documentation: nothing
     * in it is a secret, all of it must come out as it went in.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function inventories(): array
    {
        $uuid = '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0';

        return [
            'cloud server' => [[
                'id' => 4711, 'name' => 'web-1.example.com', 'status' => 'running', 'created' => '2026-01-30T23:55:00+00:00',
                'public_net' => ['ipv4' => ['ip' => '192.0.2.10', 'blocked' => false, 'dns_ptr' => 'web-1.example.com'], 'ipv6' => ['ip' => '2001:db8:85a3:8d3:1319:8a2e:370:7348/64', 'dns_ptr' => []]],
                'private_net' => [['network' => 4711, 'ip' => '10.0.0.2', 'alias_ips' => [], 'mac_address' => '86:00:ff:2a:7d:e1']],
                'server_type' => ['name' => 'cx22', 'description' => 'CX22', 'cores' => 2, 'memory' => 4.0, 'disk' => 40, 'architecture' => 'x86', 'prices' => [
                    ['location' => 'fsn1', 'price_hourly' => ['net' => '0.0060000000', 'gross' => '0.0071400000'], 'price_monthly' => ['net' => '3.7900000000', 'gross' => '4.5101000000']],
                ]],
                'datacenter' => ['name' => 'fsn1-dc14', 'description' => 'Falkenstein 1 DC 14', 'location' => ['network_zone' => 'eu-central']],
                'image' => ['name' => 'debian-13', 'os_flavor' => 'debian', 'os_version' => '13'],
                'backup_window' => '22-02', 'labels' => ['team' => 'blue', 'role' => 'web'], 'rescue_enabled' => false, 'iso' => null,
            ]],
            'dedicated server' => [[
                'server_ip' => '192.0.2.20', 'server_ipv6_net' => '2001:db8:111::', 'server_number' => 321, 'server_name' => 'db-1', 'product' => 'AX41-NVMe',
                'dc' => 'FSN1-DC8', 'traffic' => 'unlimited', 'status' => 'ready', 'cancelled' => false, 'paid_until' => '2026-12-31', 'subnet' => [['ip' => '2001:db8:111::', 'mask' => '64']],
            ]],
            'vps and its service' => [[
                'name' => 'vps-1a2b3c4d.vps.example.net', 'displayName' => 'Mail (backup MX) - 2026', 'state' => 'running', 'zone' => 'eu-west-gra',
                'model' => ['offer' => 'VPS vps2025-model1', 'vcore' => 4, 'memory' => 8192, 'disk' => 75, 'datacenter' => []],
                'bandwidth' => ['unit' => 'mbps', 'value' => 1000], 'iam' => ['urn' => 'urn:v1:eu:resource:vps:vps-1a2b3c4d', 'id' => $uuid],
                'serviceInfos' => ['status' => 'ok', 'creation' => '2024-05-01', 'expiration' => '2027-05-01', 'contactAdmin' => 'ab12345-example', 'renew' => ['automatic' => true, 'deleteAtExpiration' => false, 'period' => 12], 'possibleRenewPeriod' => [1, 12], 'renewalType' => 'automaticV2016'],
            ]],
            'domain' => [[
                'id' => $uuid, 'fqdn' => 'example.com', 'status' => ['clientTransferProhibited'], 'tld' => 'com', 'autorenew' => true, 'href' => 'https://api.example.com/v5/domain/domains/example.com',
                'dates' => ['created_at' => '2019-02-13T11:04:18Z', 'registry_ends_at' => '2027-02-13T10:04:18Z'], 'nameserver' => ['current' => 'livedns', 'hosts' => ['ns1.example.net', 'ns2.example.net']],
                'sharing_space' => ['id' => $uuid, 'name' => 'Example Team'], 'tags' => [], 'owner' => 'Example Team', 'package' => ['name' => 'cert_std_1_0_0', 'type_label' => 'Single address'],
            ]],
            'instance' => [[
                'instanceId' => 12345, 'name' => 'vmd12345', 'displayName' => 'Auth + monitoring', 'dataCenter' => 'European Union (Germany) 1', 'region' => 'EU', 'productId' => 'V45', 'productName' => 'VPS M SSD',
                'ipConfig' => ['v4' => ['ip' => '192.0.2.30', 'gateway' => '192.0.2.1', 'netmaskCidr' => 24], 'v6' => ['ip' => '2001:0db8:85a3:0000:0000:8a2e:0370:7334']], 'macAddress' => '00:50:56:00:00:01',
                'ramMb' => 8192, 'cpuCores' => 4, 'osType' => 'Linux', 'diskMb' => 409600, 'createdDate' => '2025-06-02T09:20:00.000Z', 'cancelDate' => null, 'status' => 'running', 'addOns' => [['id' => 1511, 'quantity' => 1]], 'price' => 12.99, 'currency' => 'EUR',
            ]],
            'hosted application' => [[
                'applicationId' => 'V1StGXR8_Z5jdHi6B-myT', 'name' => 'password-manager', 'appName' => 'compose-parse-neural-bandwidth-x8k2ab', 'description' => 'Team site: renewed in 2026', 'sourceType' => 'git',
                'repository' => 'https://git.example.com/Team/Site-2026.git', 'branch' => 'feature/auth', 'dockerImage' => 'quay.io/keycloak/keycloak:26.0', 'applicationStatus' => 'done', 'replicas' => 1,
                'image' => 'postgres:16-alpine@sha256:'.str_repeat('0a1b2c3d', 8), 'commit' => str_repeat('0a1b2c3d', 5), 'projectId' => str_repeat('0a1b2c3d', 4),
                'domains' => [['host' => 'auth.example.com:8443', 'port' => 8443, 'https' => true, 'path' => '/'], ['host' => 'app.example.com', 'port' => 80, 'https' => false, 'path' => '/admin']],
            ]],
            'pairs of numbers and addresses' => [['metrics' => [['name' => 'cpu', 'value' => 4], ['name' => 'price', 'value' => '4.50'], ['name' => 'gateway', 'value' => '192.0.2.1'], ['label' => 'backups', 'value' => true]]]],
            'json as a string' => [['payload' => '{ "ip": "192.0.2.1", "memory": 4.0, "name": "web-1" }', 'empty' => '', 'quoted' => '"web" server', 'bracket' => '[live] web-1']],
            'prices by currency' => [['monthly' => ['EUR' => '4.50', 'USD' => 5]]],
            'records' => [['records' => [['name' => 'www', 'type' => 'AAAA', 'content' => '2001:db8::1', 'ttl' => 300]]]],
            'uppercase machine name' => [['name' => 'SRV01', 'default' => true, 'data' => ['ip' => '192.0.2.1']]],
            'names that only resemble a secret' => [['names' => [
                'glance-web-production', 'sk-bratislava-1', 'ASIA-PACIFIC-1', 'Password Manager 2', 'Basic monitoring', 'auth.example.com',
                'Web-Production-Cluster-Frankfurt-01-Primary', '/var/lib/docker/volumes/App2-Data/Project-Name-2024/_data', 'monkey:8080', 'https://keycloak.example.com:8443/status',
            ]]],
        ];
    }

    /** @param  array<string, mixed>  $raw */
    #[DataProvider('inventories')]
    public function test_the_inventory_data_stays_readable(array $raw): void
    {
        $this->assertSame($raw, RawRedactor::redact($raw));
    }

    public function test_a_masked_entry_keeps_what_surrounds_it(): void
    {
        $login = 'user:'.self::CANARY;

        $this->assertSame([
            'list' => [['key' => 'DB_PASSWORD', 'value' => '***'], ['id' => 3, 'name' => 'stripe', 'value' => '***']],
            'repository' => 'https://***@git.example.com/app.git',
            'link' => 'https://api.example.com/x?region=1&access_token=***&z=2',
            'payload' => '{"id":1,"memory":4.0,"url":"https://***@git.example.com/app.git"}',
            'command' => ['redis-server', '--requirepass', '***', '--port', '6379'],
            'settings' => '***',
            'ip' => '192.0.2.1',
        ], RawRedactor::redact([
            'env' => ['A' => 'b'],
            'list' => [['key' => 'DB_PASSWORD', 'value' => 'x'], ['id' => 3, 'name' => 'stripe', 'value' => 'x']],
            'repository' => "https://{$login}@git.example.com/app.git",
            'link' => 'https://api.example.com/x?region=1&access_token=abc&z=2',
            'payload' => '{"id": 1, "memory": 4.0, "password": "x", "url": "https://'.$login.'@git.example.com/app.git"}',
            'command' => ['redis-server', '--requirepass', 'x', '--port', '6379'],
            'settings' => "A=b\nC=d",
            'ip' => '192.0.2.1',
        ]));
    }

    public function test_a_hostile_text_is_checked_in_a_short_time(): void
    {
        $start = microtime(true);

        foreach (['key', 'a://', ' -', 'a:', 'A_', 'aA1/', '=', "'", '{"', '[', 'A =', '-u ', 'key "', 'mysql ', 'password ', 'a:b '] as $piece) {
            RawRedactor::redact(['note' => str_repeat($piece, intdiv(65000, strlen($piece)))]);
        }

        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    public function test_a_text_larger_than_the_cap_does_not_push_out_the_rest(): void
    {
        $this->assertSame(['blob' => '***', 'name' => 'web-1'], RawRedactor::redact(['blob' => str_repeat('a ', 70000), 'name' => 'web-1']));
    }
}
