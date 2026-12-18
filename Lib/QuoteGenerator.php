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

namespace FacturaScripts\Plugins\ServiceRenewals\Lib;

use DateTimeImmutable;
use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\DataSrc\Almacenes;
use FacturaScripts\Core\DataSrc\FormasPago;
use FacturaScripts\Core\DataSrc\Series;
use FacturaScripts\Core\Lib\Calculator;
use FacturaScripts\Core\Model\Base\SalesDocument;
use FacturaScripts\Core\Tools;
use FacturaScripts\Plugins\ServiceRenewals\Model\ServiceRenewal;
use FacturaScripts\Plugins\ServiceRenewals\Model\ServiceRenewalCycle;
use FacturaScripts\Plugins\ServiceRenewals\Model\ServiceRenewalProfile;
use Throwable;

/**
 * Generación del documento de renovación de un ciclo: presupuesto o albarán
 * según el tipo efectivo de la suscripción.
 *
 * Usa las APIs del núcleo (PresupuestoCliente/AlbaranCliente + Calculator);
 * nunca escribe directamente en las tablas de documentos. Cada ciclo genera
 * como máximo un documento, sea cual sea su tipo: si el ciclo ya tiene uno,
 * se devuelve el existente.
 *
 * @author Ernesto Serrano <info@ernesto.es>
 */
final class QuoteGenerator
{
    /**
     * Genera el documento del ciclo, o devuelve el existente.
     * En caso de error deja el ciclo en estado failed con el error registrado.
     */
    public function generate(ServiceRenewal $renewal, ServiceRenewalCycle $cycle): ?SalesDocument
    {
        if (
            empty($renewal->idempresa)
            || ($cycle->service_renewal_id && (int)$cycle->service_renewal_id !== (int)$renewal->id)
        ) {
            return null;
        }

        if (!empty($cycle->quote_id)) {
            return $cycle->getQuote();
        }

        $customer = $renewal->getCustomer();
        $product = $renewal->getProduct();
        if (false === $customer->exists() || false === $product->exists()) {
            $this->markFailed($cycle, 'Customer or product not found');
            return null;
        }

        // el tipo se fija al generar: cambiar la configuración después no
        // afecta a los ciclos que ya tienen documento
        $model = ServiceRenewalProfile::DOCUMENT_MODELS[$renewal->effectiveDocumentType()];
        $class = '\\FacturaScripts\\Dinamic\\Model\\' . $model;
        $lineClass = '\\FacturaScripts\\Dinamic\\Model\\Linea' . $model;

        // fuera de la transacción: fuerza la creación de las tablas de
        // documentos que falten (no se pueden crear tablas en transacción)
        new $class();
        new $lineClass();

        $db = new DataBase();
        $ownTransaction = !$db->inTransaction();
        if ($ownTransaction && !$db->beginTransaction()) {
            return null;
        }

        try {
            // Recheck the link under lock. SQLite serializes writers without FOR UPDATE.
            $rows = $db->select(
                'SELECT quote_id FROM service_renewal_cycles WHERE id = ' . (int)$cycle->id
                . ' AND service_renewal_id = ' . (int)$renewal->id
                . ('sqlite' === $db->type() ? '' : ' FOR UPDATE')
            );
            if (empty($rows)) {
                throw new \RuntimeException('Cycle not found');
            }

            if (!empty($rows[0]['quote_id'])) {
                // otro proceso ganó la carrera: devolvemos su presupuesto
                if ($ownTransaction && !$db->commit()) {
                    throw new \RuntimeException('Could not commit the cycle check');
                }
                $cycle->reload();

                return $cycle->getQuote();
            }

            $quote = new $class();
            if (false === $quote->setSubject($customer)) {
                throw new \RuntimeException('Could not assign the customer to the quote');
            }

            $this->applyCompany($quote, (int)$renewal->idempresa);
            if (empty($quote->codserie)) {
                $quote->codserie = Series::default()->codserie;
            }

            if (false === $quote->save()) {
                throw new \RuntimeException('Could not save the quote');
            }

            $line = $quote->getNewProductLine($product->referencia);
            $line->cantidad = 1;
            if (null !== $renewal->price_override) {
                $line->pvpunitario = (float)$renewal->price_override;
            }
            $line->descripcion = $this->buildLineDescription($renewal, $cycle);
            if (false === $line->save()) {
                throw new \RuntimeException('Could not save the quote line');
            }

            $lines = $quote->getLines();
            if (false === Calculator::calculate($quote, $lines, true)) {
                throw new \RuntimeException('Could not calculate the quote totals');
            }

            $cycle->quote_id = $quote->id();
            $cycle->document_model = $model;
            $cycle->status = ServiceRenewalCycle::STATUS_QUOTE_CREATED;
            $cycle->quote_created_at = Tools::dateTime();
            $cycle->last_error = null;
            if (false === $cycle->save()) {
                throw new \RuntimeException('Could not link the quote to the cycle');
            }

            if ($ownTransaction && !$db->commit()) {
                throw new \RuntimeException('Could not commit the renewal document');
            }

            return $quote;
        } catch (Throwable $exception) {
            if (!$ownTransaction) {
                throw $exception;
            }
            $db->rollback();

            // recargamos el ciclo para descartar cambios revertidos y registramos el error
            $cycle->reload();
            $this->markFailed($cycle, $exception->getMessage());

            return null;
        }
    }

    private function applyCompany(SalesDocument $document, int $company): void
    {
        $warehouse = null;
        foreach (Almacenes::all() as $item) {
            if ($item->activo && (int)$item->idempresa === $company) {
                $warehouse ??= $item;
                if ($item->codalmacen === $document->codalmacen) {
                    $warehouse = $item;
                    break;
                }
            }
        }

        if (
            null === $warehouse || !$document->setWarehouse($warehouse->codalmacen)
            || !$document->setDate($document->fecha, $document->hora) || (int)$document->idempresa !== $company
        ) {
            throw new \RuntimeException('No active warehouse or fiscal year for the subscription company');
        }

        $methods = [];
        foreach (FormasPago::all() as $method) {
            if ($method->activa && (int)$method->idempresa === $company) {
                $methods[] = $method->codpago;
            }
        }
        if (in_array($document->codpago, $methods, true)) {
            return;
        }

        $default = FormasPago::default()->codpago;
        if (count($methods) !== 1 && !in_array($default, $methods, true)) {
            throw new \RuntimeException('No unambiguous active payment method for the subscription company');
        }
        $document->codpago = count($methods) === 1 ? $methods[0] : $default;
    }

    private function buildLineDescription(ServiceRenewal $renewal, ServiceRenewalCycle $cycle): string
    {
        // el periodo cubre desde el vencimiento actual hasta el día anterior al siguiente
        $start = $cycle->previous_expiration_date;
        $end = (new DateTimeImmutable($cycle->next_expiration_date))->modify('-1 day')->format('Y-m-d');

        $text = Tools::lang()->trans('service-renewal-quote-line', [
            '%identifier%' => (string)$renewal->service_identifier,
        ]);
        $text .= "\n" . Tools::lang()->trans('service-renewal-quote-period', [
            '%start%' => Tools::date($start),
            '%end%' => Tools::date($end),
        ]);

        return $text;
    }

    private function markFailed(ServiceRenewalCycle $cycle, string $error): void
    {
        $cycle->status = ServiceRenewalCycle::STATUS_FAILED;
        $cycle->last_error = $error;
        $cycle->save();
        Tools::log()->error('service-renewal-quote-failed', [
            '%id%' => (string)$cycle->id,
            '%error%' => $error,
        ]);
    }
}
