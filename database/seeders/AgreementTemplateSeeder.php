<?php

namespace Database\Seeders;

use App\Models\AgreementTemplate;
use App\Services\AgreementService;
use Illuminate\Database\Seeder;

class AgreementTemplateSeeder extends Seeder
{
    public function run(): void
    {
        AgreementTemplate::firstOrCreate(['name' => 'Standard residential tenancy', 'type' => 'standard'], ['body' => AgreementService::DEFAULT_BODY, 'is_default' => true]);
        AgreementTemplate::firstOrCreate(['name' => 'Standard amendment', 'type' => 'amendment'], ['body' => AgreementService::DEFAULT_BODY, 'is_default' => true]);
    }
}
