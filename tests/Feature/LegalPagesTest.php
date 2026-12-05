<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Owner 06-12 04:32: Meta asks for a public privacy policy and data deletion page before the WhatsApp app goes live. */
class LegalPagesTest extends TestCase
{
    public function test_privacy_and_data_deletion_open_without_signing_in(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('Privacy policy')->assertSee('all@moreorderz.com')->assertSee('/data-deletion', false);
        $this->get('/data-deletion')->assertOk()->assertSee('Delete my data');
    }
}
