<?php

namespace Tests\Feature;

use App\Services\PersonRoles;
use App\Services\Registry;
use Tests\TestCase;

/** Deep audit 04-12 (forms): a box that belongs to another record and that nothing fills is marked "dead" (not shown empty on a new record); a person's roles are typed on the form and saved. */
class DeepAuditFormsTest extends TestCase
{
    public function test_dead_boxes_are_marked_and_roles_are_typed_and_saved(): void
    {
        $this->actingAs($this->owner);
        $f = fn (string $form) => collect(Registry::definition($form, 'OWNER')['sections'])->flatMap(fn ($s) => $s['fields'])->keyBy('name');
        $party = $f('party');
        $this->assertFalse($party['roles']['readonly'], 'roles can be chosen'); $this->assertFalse($party['roles']['dead']);
        $this->assertTrue($party['companies']['dead'], 'a box of another table that nothing fills'); $this->assertTrue($party['first_name']['stored']); $this->assertFalse($party['first_name']['dead']);
        $this->assertFalse($f('product')['stock']['required'], 'a figure worked out from the ledger is never asked for');
        $this->assertSame([5, 7], PersonRoles::given(['roles' => '5,7']), 'the Roles box of the person form is saved');
        foreach (['t_src_po', 'supplier', 'brand', 'location'] as $form) foreach ($f($form) as $n => $x) if ($x['required']) $this->assertFalse($x['dead'], "$form.$n is required and can be typed");
    }
}
