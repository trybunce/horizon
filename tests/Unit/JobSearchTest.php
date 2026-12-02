<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\JobSearch;
use Laravel\Horizon\Tests\UnitTest;
use PHPUnit\Framework\Attributes\DataProvider;

class JobSearchTest extends UnitTest
{
    #[DataProvider('searches')]
    public function test_jobs_are_matched_by_class_name_and_arguments($query, $arguments, $expected)
    {
        $this->assertSame($expected, (new JobSearch($query))->matches('App\Jobs\SendInvoice', $arguments));
    }

    public static function searches()
    {
        $nested = ['order' => ['checkout' => ['id' => 3], 'items' => [['sku' => 'A-1'], ['sku' => 'B-2']]]];
        $user = ['user' => ['class' => 'App\Models\User', 'key' => 12]];

        return [
            'empty query' => ['', null, true],
            'class name substring' => ['sendinv', null, true],
            'fully qualified class name' => ['App\Jobs\SendInvoice', null, true],
            'other class name' => ['Refund', null, false],
            'bare word argument name' => ['checkoutId', ['checkout_id' => 3], true],
            'bare word argument value' => ['lovelace', ['customer' => 'Ada Lovelace'], true],
            'bare number is not a list index' => ['1', ['ids' => [7, 8]], false],
            'bare number value' => ['8', ['ids' => [7, 8]], true],
            'key and value' => ['checkout_id: 3', ['checkout_id' => 3], true],
            'key without space' => ['checkout_id:3', ['checkout_id' => 3], true],
            'camel case key' => ['checkoutId: 3', ['checkout_id' => 3], true],
            'dotted key' => ['checkout.id: 3', ['checkout_id' => 3], true],
            'upper case key' => ['CHECKOUT-ID: 3', ['checkout_id' => 3], true],
            'other key' => ['checkout_id: 3', ['invoice_id' => 3], false],
            'nested leaf name' => ['id: 3', $nested, true],
            'nested trailing path' => ['checkout_id: 3', $nested, true],
            'nested full path' => ['order.checkout.id: 3', $nested, true],
            'nested partial segment' => ['heckout_id: 3', $nested, false],
            'nested list items' => ['items.sku: b-2', $nested, true],
            'container contains value' => ['order: 3', $nested, true],
            'model key' => ['user: 12', $user, true],
            'model class' => ['user: models\user', $user, true],
            'numeric value is exact' => ['checkout_id: 3', ['checkout_id' => 30], false],
            'numeric value matches numeric string' => ['checkout_id: 3', ['checkout_id' => '3'], true],
            'numeric value does not match text' => ['checkout_id: 3', ['checkout_id' => 'A3'], false],
            'text value substring ignoring case' => ['name: ada', ['name' => 'Ada Lovelace'], true],
            'quoted value' => ['name: "Ada Lovelace"', ['name' => 'Ada Lovelace'], true],
            'quoted value mismatch' => ['name: "Ada Lovelace"', ['name' => 'Ada Byron'], false],
            'quoted bare words' => ['"ada lovelace"', ['name' => 'Ada Lovelace'], true],
            'empty quoted value requires the key' => ['name: ""', ['name' => 'Ada'], true],
            'boolean value' => ['notify: true', ['notify' => true], true],
            'all terms match' => ['SendInvoice checkout_id: 3 name: ada', ['checkout_id' => 3, 'name' => 'Ada'], true],
            'one term does not match' => ['SendInvoice checkout_id: 3 name: bob', ['checkout_id' => 3, 'name' => 'Ada'], false],
            'class term does not match' => ['Refund checkout_id: 3', ['checkout_id' => 3], false],
            'key without arguments' => ['checkout_id: 3', null, false],
        ];
    }
}
