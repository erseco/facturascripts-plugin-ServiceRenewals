<?php

/**
 * This file is part of ServiceRenewals plugin for FacturaScripts.
 * Copyright (C) 2026 Ernesto Serrano <info@ernesto.es>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace FacturaScripts\Plugins\ServiceRenewals\Controller;

use FacturaScripts\Core\DataSrc\Empresas;
use FacturaScripts\Core\Lib\ExtendedController\PanelController;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Plugins\ServiceRenewals\Model\ServiceRenewal;

/**
 * Configuración global del plugin en Administración.
 *
 * Guarda los valores mediante el modelo Settings del núcleo (grupo
 * ServiceRenewals); la vista es XMLView/ServiceRenewalsConfig.xml.
 *
 * @author Ernesto Serrano <info@ernesto.es>
 */
class ServiceRenewalsConfig extends PanelController
{
    public array $pending = [];
    public array $companies = [];

    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'admin';
        $data['title'] = 'service-renewals';
        $data['icon'] = 'fa-solid fa-arrows-rotate';

        return $data;
    }

    protected function createViews(): void
    {
        $this->createViewsConfig();
        if ($this->canAssign() && ServiceRenewal::count([Where::isNull('idempresa')])) {
            $this->addHtmlView(
                'PendingRenewals',
                'Tab/PendingRenewals',
                'ServiceRenewal',
                'service-renewals-pending-company',
                'fa-solid fa-building'
            );
        }
    }

    protected function createViewsConfig(string $viewName = 'ServiceRenewalsConfig'): void
    {
        $this->addEditView($viewName, 'Settings', 'service-renewals', 'fa-solid fa-gear');
    }

    private function canAssign(): bool
    {
        return !empty($this->user->admin) && $this->permissions->allowUpdate;
    }

    protected function execPreviousAction($action)
    {
        if ('assign-company' !== $action) {
            return parent::execPreviousAction($action);
        }
        if (!$this->canAssign() || !$this->request->isMethod('POST') || !$this->validateFormToken()) {
            Tools::log()->warning('not-allowed-modify');
            return true;
        }

        $id = $this->request->request->getInt('renewal');
        $company = $this->request->request->getInt('company');
        // Only this migration may assign a legacy row. A stale form cannot replace its owner.
        if (
            !$id || !$company || !Empresas::get($company)->exists()
            || !ServiceRenewal::table()->whereEq('id', $id)->whereNull('idempresa')->update(['idempresa' => $company])
            || (int)ServiceRenewal::find($id)?->idempresa !== $company
        ) {
            Tools::log()->warning('service-renewal-invalid-company');
            return true;
        }
        Tools::log()->notice('record-updated-correctly');
        return true;
    }

    protected function loadData($viewName, $view)
    {
        if ('PendingRenewals' === $viewName && $this->canAssign()) {
            $this->pending = ServiceRenewal::all([Where::isNull('idempresa')], ['id' => 'ASC'], 0, 50);
            $this->companies = Empresas::all();
        }
        if ('ServiceRenewalsConfig' === $viewName) {
            $view->loadData('ServiceRenewals');
            $view->model->name = 'ServiceRenewals';
        }
    }
}
