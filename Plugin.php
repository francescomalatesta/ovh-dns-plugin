<?php

namespace App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterDNSProvider;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\DNSProviders\OVH;
use App\Vito\Plugins\Francescomalatesta\OvhDnsPlugin\Support\OvhClient;

class Plugin extends AbstractPlugin
{
    protected string $name = 'OVHcloud DNS';

    protected string $description = 'Manage the DNS zones of your OVHcloud domains from Vito.';

    public function boot(): void
    {
        RegisterDNSProvider::make(OVH::id())
            ->label('OVHcloud')
            ->handler(OVH::class)
            ->form(DynamicForm::make($this->fields(editing: false)))
            ->editForm(DynamicForm::make($this->fields(editing: true)))
            ->proxyTypes([])
            ->supportsCreatedAt(false)
            ->register();
    }

    /**
     * @return list<DynamicField>
     */
    private function fields(bool $editing): array
    {
        $keep = 'Leave empty to keep the current value.';

        return [
            DynamicField::make('endpoint')
                ->select()
                ->label('API region')
                ->options(array_keys(OvhClient::ENDPOINTS))
                ->default('ovh-eu')
                ->description('ovh-eu for OVHcloud Europe, ovh-ca for Canada, ovh-us for the United States.'),
            DynamicField::make('application_key')
                ->text()
                ->label('Application key')
                ->description($editing ? $keep : 'Create the keys at https://auth.eu.ovhcloud.com/api/createToken with access to /domain/zone.'),
            ($editing ? DynamicField::make('application_secret')->passwordWithToggle() : DynamicField::make('application_secret')->password())
                ->label('Application secret')
                ->description($editing ? $keep : ''),
            ($editing ? DynamicField::make('consumer_key')->passwordWithToggle() : DynamicField::make('consumer_key')->password())
                ->label('Consumer key')
                ->description($editing ? $keep : 'Grant GET /domain/zone and GET, POST, PUT, DELETE /domain/zone/*.'),
        ];
    }
}
