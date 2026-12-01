<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\States\TaxExemptionState\ApprovedState;
use AIArmada\Tax\States\TaxExemptionState\PendingState;
use AIArmada\Tax\States\TaxExemptionState\RejectedState;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * 🎭 SHOWCASE: Complete Tax System
 *
 * Demonstrates ALL features of the tax package:
 * - Tax Zones (Country, State, Postcode-based)
 * - Tax Classes (Standard, Reduced, Zero-rate)
 * - Tax Rates (Simple, Compound, Shipping)
 * - Tax Exemptions (Pending, Approved, Rejected)
 */
final class TaxShowcaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->command->info('🎭 Creating Tax Showcase Data...');

        $this->command->info('  → Creating Tax Classes...');

        $standardClass = TaxClass::create([
            'name' => 'Standard Rate',
            'slug' => 'standard',
            'description' => 'Standard tax rate for most goods and services',
            'is_default' => true,
            'is_active' => true,
            'position' => 1,
        ]);

        $reducedClass = TaxClass::create([
            'name' => 'Reduced Rate',
            'slug' => 'reduced',
            'description' => 'Reduced rate for essential goods',
            'is_default' => false,
            'is_active' => true,
            'position' => 2,
        ]);

        $zeroClass = TaxClass::create([
            'name' => 'Zero Rate',
            'slug' => 'zero',
            'description' => 'Zero-rated goods (exports, basic food items)',
            'is_default' => false,
            'is_active' => true,
            'position' => 3,
        ]);

        $digitalClass = TaxClass::create([
            'name' => 'Digital Services',
            'slug' => 'digital',
            'description' => 'Tax class for digital goods and services',
            'is_default' => false,
            'is_active' => true,
            'position' => 4,
        ]);

        $luxuryClass = TaxClass::create([
            'name' => 'Luxury Goods',
            'slug' => 'luxury',
            'description' => 'Higher tax rate for luxury items',
            'is_default' => false,
            'is_active' => true,
            'position' => 5,
        ]);

        $this->command->info('  → Creating Tax Zones...');

        $malaysiaZone = TaxZone::create([
            'name' => 'Malaysia (All States)',
            'code' => 'MY-ALL',
            'description' => 'Default tax zone for Malaysia',
            'type' => 'country',
            'countries' => ['MY'],
            'states' => null,
            'postcodes' => null,
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        $labuanZone = TaxZone::create([
            'name' => 'Labuan (Special Zone)',
            'code' => 'MY-LBN',
            'description' => 'Labuan International Business and Financial Centre - Special tax treatment',
            'type' => 'state',
            'countries' => ['MY'],
            'states' => ['Labuan'],
            'postcodes' => ['87*'],
            'priority' => 50,
            'is_default' => false,
            'is_active' => true,
        ]);

        $eastMalaysiaZone = TaxZone::create([
            'name' => 'East Malaysia',
            'code' => 'MY-EAST',
            'description' => 'Sabah and Sarawak states',
            'type' => 'state',
            'countries' => ['MY'],
            'states' => ['Sabah', 'Sarawak'],
            'postcodes' => null,
            'priority' => 40,
            'is_default' => false,
            'is_active' => true,
        ]);

        $singaporeZone = TaxZone::create([
            'name' => 'Singapore',
            'code' => 'SG',
            'description' => 'Singapore GST Zone',
            'type' => 'country',
            'countries' => ['SG'],
            'states' => null,
            'postcodes' => null,
            'priority' => 20,
            'is_default' => false,
            'is_active' => true,
        ]);

        $thailandZone = TaxZone::create([
            'name' => 'Thailand',
            'code' => 'TH',
            'description' => 'Thailand VAT Zone',
            'type' => 'country',
            'countries' => ['TH'],
            'states' => null,
            'postcodes' => null,
            'priority' => 20,
            'is_default' => false,
            'is_active' => true,
        ]);

        $indonesiaZone = TaxZone::create([
            'name' => 'Indonesia',
            'code' => 'ID',
            'description' => 'Indonesia PPN Zone',
            'type' => 'country',
            'countries' => ['ID'],
            'states' => null,
            'postcodes' => null,
            'priority' => 20,
            'is_default' => false,
            'is_active' => true,
        ]);

        $euZone = TaxZone::create([
            'name' => 'European Union',
            'code' => 'EU',
            'description' => 'EU VAT Zone',
            'type' => 'country',
            'countries' => ['DE', 'FR', 'IT', 'ES', 'NL', 'BE', 'AT', 'PT', 'PL'],
            'states' => null,
            'postcodes' => null,
            'priority' => 15,
            'is_default' => false,
            'is_active' => true,
        ]);

        $rowZone = TaxZone::create([
            'name' => 'Rest of World',
            'code' => 'ROW',
            'description' => 'International sales - typically zero-rated for exports',
            'type' => 'country',
            'countries' => [],
            'states' => null,
            'postcodes' => null,
            'priority' => 1,
            'is_default' => false,
            'is_active' => true,
        ]);

        $this->command->info('  → Creating Tax Rates...');

        TaxRate::create([
            'zone_id' => $malaysiaZone->id,
            'tax_class' => 'standard',
            'name' => 'SST Standard (Goods)',
            'description' => 'Sales and Service Tax for standard goods',
            'rate' => 600,
            'is_compound' => false,
            'is_shipping' => true,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $malaysiaZone->id,
            'tax_class' => 'digital',
            'name' => 'SST Digital Services',
            'description' => 'Digital service tax',
            'rate' => 800,
            'is_compound' => false,
            'is_shipping' => false,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $malaysiaZone->id,
            'tax_class' => 'reduced',
            'name' => 'SST Reduced',
            'description' => 'Reduced rate for essential goods',
            'rate' => 0,
            'is_compound' => false,
            'is_shipping' => false,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $malaysiaZone->id,
            'tax_class' => 'luxury',
            'name' => 'Luxury Tax',
            'description' => 'Additional tax for luxury goods',
            'rate' => 1000,
            'is_compound' => true,
            'is_shipping' => false,
            'priority' => 5,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $labuanZone->id,
            'tax_class' => 'standard',
            'name' => 'Labuan Tax Incentive',
            'description' => 'Special economic zone - reduced rate',
            'rate' => 300,
            'is_compound' => false,
            'is_shipping' => true,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $eastMalaysiaZone->id,
            'tax_class' => 'standard',
            'name' => 'East Malaysia SST',
            'description' => 'Slightly lower rate for East Malaysia',
            'rate' => 500,
            'is_compound' => false,
            'is_shipping' => true,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $singaporeZone->id,
            'tax_class' => 'standard',
            'name' => 'Singapore GST',
            'description' => 'Goods and Services Tax',
            'rate' => 900,
            'is_compound' => false,
            'is_shipping' => true,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $thailandZone->id,
            'tax_class' => 'standard',
            'name' => 'Thailand VAT',
            'description' => 'Value Added Tax',
            'rate' => 700,
            'is_compound' => false,
            'is_shipping' => true,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $indonesiaZone->id,
            'tax_class' => 'standard',
            'name' => 'Indonesia PPN',
            'description' => 'Pajak Pertambahan Nilai',
            'rate' => 1100,
            'is_compound' => false,
            'is_shipping' => true,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $euZone->id,
            'tax_class' => 'standard',
            'name' => 'EU VAT Standard',
            'description' => 'Standard EU VAT Rate',
            'rate' => 2000,
            'is_compound' => false,
            'is_shipping' => true,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $euZone->id,
            'tax_class' => 'reduced',
            'name' => 'EU VAT Reduced',
            'description' => 'Reduced VAT for essential goods',
            'rate' => 700,
            'is_compound' => false,
            'is_shipping' => false,
            'priority' => 10,
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $rowZone->id,
            'tax_class' => 'standard',
            'name' => 'Export (Zero Rate)',
            'description' => 'Zero-rated for international exports',
            'rate' => 0,
            'is_compound' => false,
            'is_shipping' => false,
            'priority' => 10,
            'is_active' => true,
        ]);

        $this->command->info('  → Creating Tax Exemptions...');

        $user = User::first();

        if ($user !== null) {
            TaxExemption::create([
                'exemptable_id' => $user->id,
                'exemptable_type' => $user->getMorphClass(),
                'tax_zone_id' => $malaysiaZone->id,
                'reason' => 'Government Educational Institution',
                'certificate_number' => 'GOV-EDU-2024-001234',
                'document_path' => null,
                'status' => ApprovedState::class,
                'rejection_reason' => null,
                'verified_at' => now()->subDays(30),
                'starts_at' => now()->subDays(30),
                'expires_at' => now()->addYear(),
            ]);

            TaxExemption::create([
                'exemptable_id' => $user->id,
                'exemptable_type' => $user->getMorphClass(),
                'tax_zone_id' => null,
                'reason' => 'Registered Non-Profit Organization',
                'certificate_number' => 'NPO-2024-005678',
                'document_path' => null,
                'status' => PendingState::class,
                'rejection_reason' => null,
                'verified_at' => null,
                'starts_at' => now(),
                'expires_at' => now()->addYears(2),
            ]);

            TaxExemption::create([
                'exemptable_id' => $user->id,
                'exemptable_type' => $user->getMorphClass(),
                'tax_zone_id' => $singaporeZone->id,
                'reason' => 'Diplomatic Mission',
                'certificate_number' => 'DIP-2024-INVALID',
                'document_path' => null,
                'status' => RejectedState::class,
                'rejection_reason' => 'Certificate number could not be verified with issuing authority. Please provide a valid diplomatic ID.',
                'verified_at' => now()->subDays(7),
                'starts_at' => now(),
                'expires_at' => now()->addYear(),
            ]);

            TaxExemption::create([
                'exemptable_id' => $user->id,
                'exemptable_type' => $user->getMorphClass(),
                'tax_zone_id' => $malaysiaZone->id,
                'reason' => 'Pioneer Status (Expired)',
                'certificate_number' => 'PIONEER-2022-001',
                'document_path' => null,
                'status' => ApprovedState::class,
                'rejection_reason' => null,
                'verified_at' => now()->subYears(2),
                'starts_at' => now()->subYears(2),
                'expires_at' => now()->subMonths(6),
            ]);
        }

        $this->command->info('✅ Tax Showcase Complete!');
        $this->command->info('   - ' . TaxClass::count() . ' Tax Classes');
        $this->command->info('   - ' . TaxZone::count() . ' Tax Zones');
        $this->command->info('   - ' . TaxRate::count() . ' Tax Rates');
        $this->command->info('   - ' . TaxExemption::count() . ' Tax Exemptions');
    }
}
