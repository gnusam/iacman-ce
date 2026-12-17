<?php

namespace Tests\Unit;

use IacMan\Support\PickFields;
use PHPUnit\Framework\TestCase;

class PickFieldsTest extends TestCase
{
    public function test_it_copies_only_the_named_paths_and_keeps_their_place_in_the_tree(): void
    {
        $data = [
            'id' => 7,
            'name' => 'one',
            'root_password' => 'x',
            'server_type' => ['name' => 'type-1', 'cores' => 2, 'prices' => [['price_monthly' => ['net' => '1.00']]]],
        ];

        $this->assertSame(
            ['id' => 7, 'server_type' => ['name' => 'type-1', 'cores' => 2]],
            PickFields::from($data, ['id', 'server_type.name', 'server_type.cores']),
        );
    }

    public function test_a_path_that_ends_on_an_array_copies_all_of_it(): void
    {
        $this->assertSame(
            ['labels' => ['team' => 'blue']],
            PickFields::from(['labels' => ['team' => 'blue'], 'other' => 1], ['labels']),
        );
    }

    public function test_a_missing_field_or_a_scalar_where_a_branch_was_expected_is_left_out(): void
    {
        $this->assertSame([], PickFields::from(['image' => null, 'name' => 'n'], ['image.name', 'ghost.deeper', 'name.first']));
    }

    public function test_a_wildcard_walks_every_element_of_a_list(): void
    {
        $data = ['private_net' => [
            ['network' => 1, 'ip' => '192.0.2.1', 'mac_address' => 'aa'],
            ['network' => 2, 'ip' => '192.0.2.2', 'mac_address' => 'bb'],
        ]];

        $this->assertSame(
            ['private_net' => [['network' => 1, 'ip' => '192.0.2.1'], ['network' => 2, 'ip' => '192.0.2.2']]],
            PickFields::from($data, ['private_net.*.network', 'private_net.*.ip']),
        );
    }

    public function test_a_wildcard_on_a_map_copies_nothing(): void
    {
        $this->assertSame([], PickFields::from(['map' => ['a' => ['ip' => 'x']]], ['map.*.ip']));
    }

    public function test_a_present_null_is_kept(): void
    {
        $this->assertSame(['server' => null], PickFields::from(['server' => null], ['server']));
    }
}
