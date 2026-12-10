<?php

namespace Database\Seeders;

use App\Models\Application;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Seats\SeatService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Creates OptiNexus identities, OptiFleet access, and application roles for the
 * Demo Ekosistem tenant. Run after the OptiFleet manifest and app assignment
 * have been imported: php artisan db:seed --class=Database\\Seeders\\DemoEkosistemAccessSeeder.
 *
 * New passwords are generated only at first creation and printed once so the
 * operator can store them outside source control. Existing identity passwords
 * are never changed or disclosed.
 */
class DemoEkosistemAccessSeeder extends Seeder
{
    private const TENANT_NAME = 'Demo Ekosistem';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) && ! filter_var(env('ECOSYSTEM_ALLOW_DEMO_SEED', false), FILTER_VALIDATE_BOOL)) {
            throw new LogicException('Demo Ekosistem access is local-only. Set ECOSYSTEM_ALLOW_DEMO_SEED=true to allow it elsewhere.');
        }

        $tenants = Tenant::query()->where('name', self::TENANT_NAME)->get();
        if ($tenants->count() !== 1) {
            throw new LogicException('Expected exactly one active OptiNexus tenant named Demo Ekosistem.');
        }
        $tenant = $tenants->first();
        if ($tenant->status !== Tenant::STATUS_ACTIVE) {
            throw new LogicException('The Demo Ekosistem OptiNexus tenant is not active.');
        }

        $application = Application::query()->where('application_code', 'optifleet')->firstOrFail();
        $assigned = DB::table('tenant_applications')
            ->where('tenant_id', $tenant->id)->where('application_id', $application->id)->where('status', 'ACTIVE')->exists();
        if (! $assigned) {
            throw new LogicException('OptiFleet must be actively assigned to the Demo Ekosistem tenant before this seeder runs.');
        }

        $rolePermissions = $this->rolePermissions();
        $newCredentials = DB::transaction(function () use ($tenant, $application, $rolePermissions): array {
            $roles = [];
            foreach ($rolePermissions as $name => $permissionNames) {
                $permissionKeys = array_map(fn (string $name): string => 'optifleet.'.$name, $permissionNames);
                $permissions = Permission::query()
                    ->where('application_id', $application->id)
                    ->where('status', Permission::STATUS_ACTIVE)
                    ->whereIn('permission_key', $permissionKeys)
                    ->pluck('id', 'permission_key');
                $missing = array_values(array_diff($permissionKeys, $permissions->keys()->all()));
                if ($missing !== []) {
                    throw new LogicException("Cannot create {$name}; OptiFleet permissions are missing: ".implode(', ', $missing));
                }

                $role = Role::query()->updateOrCreate(
                    [
                        'tenant_id' => $tenant->id,
                        'application_id' => $application->id,
                        'code' => 'DEMO_FLEET_'.Str::upper(Str::snake($name)),
                    ],
                    [
                        'name' => $name,
                        'description' => $name.' role for Demo Ekosistem',
                        'role_type' => Role::TYPE_APPLICATION,
                        'is_system' => true,
                        'auto_capability_permissions' => false,
                        'status' => Role::STATUS_ACTIVE,
                    ]
                );
                $role->permissions()->sync($permissions->mapWithKeys(
                    fn (string $id): array => [$id => ['id' => (string) Str::uuid()]]
                )->all());
                $roles[$name] = $role;
            }

            $newCredentials = [];
            foreach ([
                'Workshop Manager' => ['email' => 'workshop.manager@demo-ekosistem.test', 'name' => 'Workshop Manager Demo Ekosistem'],
                'Warehouse Manager' => ['email' => 'warehouse.manager@demo-ekosistem.test', 'name' => 'Warehouse Manager Demo Ekosistem'],
                'Procurement Officer' => ['email' => 'procurement.officer@demo-ekosistem.test', 'name' => 'Procurement Officer Demo Ekosistem'],
                'Fleet Manager' => ['email' => 'fleet.manager@demo-ekosistem.test', 'name' => 'Fleet Manager Demo Ekosistem'],
                'Accounting' => ['email' => 'accounting@demo-ekosistem.test', 'name' => 'Accounting Demo Ekosistem'],
                'Operation Director' => ['email' => 'operation.director@demo-ekosistem.test', 'name' => 'Operation Director Demo Ekosistem'],
                'Finance Director' => ['email' => 'finance.director@demo-ekosistem.test', 'name' => 'Finance Director Demo Ekosistem'],
            ] as $roleName => $definition) {
                $user = User::query()->whereRaw('lower(email) = ?', [Str::lower($definition['email'])])->first();
                if (! $user) {
                    $plainPassword = Str::random(32);
                    $user = User::query()->create([
                        'name' => $definition['name'],
                        'email' => $definition['email'],
                        'password' => $plainPassword,
                        'status' => User::STATUS_ACTIVE,
                    ]);
                    $user->forceFill([
                        'email_verified_at' => now(),
                        'email_verification_method' => User::EMAIL_VERIFIED_BY_OPERATOR,
                        'activation_started_at' => now(),
                        'activated_at' => now(),
                        'password_change_required' => false,
                    ])->save();
                    $newCredentials[] = ['email' => $definition['email'], 'password' => $plainPassword];
                } elseif ($user->status !== User::STATUS_ACTIVE || $user->email_verified_at === null) {
                    throw new LogicException("Existing OptiNexus identity {$definition['email']} is not active and verified; it was not modified.");
                }

                if ($user->userRoles()->whereNull('tenant_id')->exists()) {
                    throw new LogicException("Existing OptiNexus identity {$definition['email']} has a global role; it was not modified.");
                }

                $membership = TenantMembership::query()->firstOrCreate(
                    ['user_id' => $user->id, 'tenant_id' => $tenant->id],
                    ['status' => TenantMembership::STATUS_ACTIVE, 'is_tenant_admin' => false]
                );
                if ($membership->status !== TenantMembership::STATUS_ACTIVE) {
                    throw new LogicException("Existing Demo Ekosistem membership for {$definition['email']} is not active; it was not modified.");
                }

                app(SeatService::class)->grantAccess($tenant, $application, $user);
                UserRole::query()->firstOrCreate([
                    'user_id' => $user->id,
                    'tenant_id' => $tenant->id,
                    'role_id' => $roles[$roleName]->id,
                ]);
            }

            return $newCredentials;
        });

        if ($newCredentials !== []) {
            $this->command?->warn('New Demo Ekosistem credentials (shown only once; store securely):');
            foreach ($newCredentials as $credential) {
                $this->command?->line($credential['email']."\t".$credential['password']);
            }
        } else {
            $this->command?->info('Demo Ekosistem OptiNexus identities already exist; passwords were not changed or disclosed.');
        }
    }

    /** @return array<string, list<string>> */
    private function rolePermissions(): array
    {
        return [
            'Workshop Manager' => [
                'vehicle.view', 'vehicle.status.update', 'inspection.view', 'inspection.review',
                'maintenance_policy.view', 'maintenance_schedule.view', 'maintenance_schedule.manage',
                'maintenance_request.view', 'maintenance_request.review', 'maintenance_request.approve', 'maintenance_request.reject', 'maintenance_request.convert_work_order',
                'breakdown.view', 'breakdown.review', 'breakdown.resolve',
                'work_order.view', 'work_order.submit', 'work_order.approve', 'work_order.reject', 'work_order.assign',
                'work_order.schedule', 'work_order.start', 'work_order.pause', 'work_order.complete', 'work_order.cancel', 'work_order.close',
                'work_order.estimate', 'diagnosis.manage', 'maintenance_job.manage',
                'worker.view', 'worker.manage', 'worker.assign',
                'workspace.view', 'workspace.manage', 'workspace.reserve', 'workspace.approve', 'workspace.block',
                'qc.view', 'qc.perform', 'qc.approve', 'qc.reject', 'vehicle_release.perform', 'maintenance_history.view',
            ],
            'Warehouse Manager' => [
                'product.view', 'product.create', 'product.update',
                'inventory.view', 'inventory.issue', 'inventory.return', 'inventory.adjust', 'inventory.stock_opname', 'inventory.scrap',
                'part_request.view', 'part_request.create', 'part_request.approve', 'part_request.reject', 'part_request.issue',
                'part_return.view', 'part_return.process', 'stock_transfer.view', 'stock_transfer.create', 'stock_transfer.approve',
                'stock_transfer.dispatch', 'stock_transfer.receive',
                'purchase_request.view', 'purchase_request.create', 'purchase_request.submit', 'purchase_request.approve',
                'rfq.view', 'rfq.manage', 'quotation.view', 'quotation.manage', 'quotation.select',
                'purchase_order.view', 'purchase_order.create', 'purchase_order.approve', 'purchase_order.issue',
                'goods_receipt.view', 'goods_receipt.post', 'purchase_return.create', 'purchase_return.decide',
                'purchase_return.receive_redelivery', 'vendor_invoice.view', 'partner.view', 'partner.manage',
                'tire.view', 'tire.manage', 'tire.install', 'tire.rotate', 'tire.inspect', 'tire.remove', 'rim.view', 'rim.manage',
                'component_asset.view', 'component_asset.manage', 'component_asset.install', 'component_asset.remove',
            ],
            'Procurement Officer' => [
                'product.view', 'product.create', 'product.update', 'partner.view', 'partner.manage',
                'inventory.view', 'purchase_request.view', 'purchase_request.create', 'purchase_request.submit', 'purchase_request.approve',
                'rfq.view', 'rfq.manage', 'quotation.view', 'quotation.manage', 'quotation.select',
                'purchase_order.view', 'purchase_order.create', 'purchase_order.approve', 'purchase_order.issue',
                'goods_receipt.view', 'goods_receipt.post', 'purchase_return.create', 'purchase_return.decide',
                'purchase_return.receive_redelivery', 'vendor_invoice.view', 'analytics.procurement.view', 'analytics.vendor.view',
            ],
            'Fleet Manager' => [
                'branch.view', 'workshop.view', 'warehouse.view', 'vehicle_category.view', 'vehicle_brand.view',
                'vehicle.view', 'vehicle.create', 'vehicle.update', 'vehicle.assign', 'vehicle.transfer', 'vehicle.status.update',
                'inspection.view', 'inspection.create', 'inspection.perform', 'inspection.submit',
                'maintenance_policy.view', 'maintenance_schedule.view', 'maintenance_schedule.manage',
                'maintenance_request.view', 'maintenance_request.create', 'breakdown.view', 'breakdown.report',
                'work_order.view', 'work_order.create', 'work_order.update', 'diagnosis.manage', 'maintenance_job.manage',
                'worker.view', 'workspace.view', 'maintenance_history.view', 'product.view',
            ],
            'Accounting' => [
                'vendor_invoice.view', 'vendor_invoice.pay', 'inventory_valuation.view', 'inventory_valuation.verify',
                'analytics.cost.view', 'analytics.inventory.view', 'analytics.procurement.view', 'analytics.vendor.view',
                'workshop_invoice.view', 'workshop_invoice.upload_payment', 'workshop_invoice.view_settlement_history',
                'external_work_order_invoice.view', 'external_work_order_invoice.settle',
                'purchase_order.view', 'goods_receipt.view', 'purchase_return.decide',
            ],
            'Operation Director' => [
                'branch.view', 'workshop.view', 'warehouse.view', 'vehicle_category.view', 'vehicle_brand.view',
                'vehicle.view', 'inspection.view', 'maintenance_policy.view', 'maintenance_schedule.view',
                'maintenance_request.view', 'breakdown.view', 'work_order.view', 'worker.view', 'workspace.view',
                'maintenance_history.view', 'product.view', 'inventory.view', 'partner.view', 'purchase_request.view',
                'purchase_order.view', 'goods_receipt.view', 'tire.view', 'rim.view', 'component_asset.view',
                'analytics.overview.view', 'analytics.fleet.view', 'analytics.maintenance.view', 'analytics.work_order.view',
                'analytics.breakdown.view', 'analytics.workshop.view', 'analytics.mechanic.view', 'analytics.inventory.view',
                'analytics.procurement.view', 'analytics.vendor.view', 'analytics.tire.view', 'analytics.component.view',
                'analytics.warranty.view', 'maintenance_request.approve', 'work_order.approve', 'work_order.close',
                'purchase_request.approve', 'purchase_order.approve', 'stock_transfer.approve',
            ],
            'Finance Director' => [
                'vendor_invoice.view', 'vendor_invoice.pay', 'inventory_valuation.view', 'inventory_valuation.verify',
                'analytics.overview.view', 'analytics.inventory.view', 'analytics.procurement.view', 'analytics.vendor.view', 'analytics.cost.view',
                'purchase_request.view', 'purchase_request.approve', 'purchase_order.view', 'purchase_order.approve',
                'goods_receipt.view', 'purchase_return.decide', 'workshop_invoice.view', 'workshop_invoice.view_settlement_history',
                'external_work_order_invoice.view', 'external_work_order_invoice.settle',
            ],
        ];
    }
}
