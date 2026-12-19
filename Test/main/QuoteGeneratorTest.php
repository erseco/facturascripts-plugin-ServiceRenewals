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

namespace FacturaScripts\Test\Plugins;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\DataSrc\Almacenes;
use FacturaScripts\Core\DataSrc\Empresas;
use FacturaScripts\Core\DataSrc\FormasPago;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Ejercicio;
use FacturaScripts\Dinamic\Model\FormaPago;
use FacturaScripts\Dinamic\Model\PresupuestoCliente;
use FacturaScripts\Plugins\ServiceRenewals\Lib\NotificationService;
use FacturaScripts\Plugins\ServiceRenewals\Lib\QuoteGenerator;
use FacturaScripts\Plugins\ServiceRenewals\Lib\RenewalCycleService;
use FacturaScripts\Plugins\ServiceRenewals\Model\ServiceRenewal;
use FacturaScripts\Plugins\ServiceRenewals\Model\ServiceRenewalCycle;
use PHPUnit\Framework\TestCase;

/**
 * Tests de la generación de presupuestos de renovación.
 *
 * @author Ernesto Serrano <info@ernesto.es>
 */
final class QuoteGeneratorTest extends TestCase
{
    use ServiceRenewalsFixtures;

    /** @var object[] */
    private $cleanup = [];

    protected function setUp(): void
    {
        // estos tests necesitan los datos básicos de la instalación (empresa, almacén, serie)
        if (empty(Empresas::default()->idempresa) || empty(Almacenes::all())) {
            $this->markTestSkipped('Core default data is not installed');
        }
    }

    protected function tearDown(): void
    {
        // borramos en orden inverso de creación para respetar las claves foráneas
        foreach (array_reverse($this->cleanup) as $model) {
            $model->delete();
        }
        $this->cleanup = [];
    }

    public function testGeneratesQuoteForTheRightCustomerWithProductLine(): void
    {
        [$renewal, $cycle] = $this->makeRenewalWithCycle();

        $quote = (new QuoteGenerator())->generate($renewal, $cycle);
        $this->assertNotNull($quote);
        $this->cleanup[] = $quote;

        $this->assertSame($renewal->codcustomer, $quote->codcliente);

        $lines = $quote->getLines();
        $this->assertCount(1, $lines);
        $this->assertSame($renewal->getProduct()->referencia, $lines[0]->referencia);
        $this->assertEqualsWithDelta(25.0, $lines[0]->pvpunitario, 0.001, 'Must use the product price');

        // la descripción incluye identificador y periodo, y nada más: el proveedor
        // se queda en la ficha de la suscripción, fuera del presupuesto
        $this->assertStringContainsString($renewal->service_identifier, $lines[0]->descripcion);
        $this->assertStringContainsString('15-09-2026', $lines[0]->descripcion);
        $this->assertStringNotContainsString('Test Provider', $lines[0]->descripcion);

        // el ciclo queda vinculado y en estado quote_created
        $cycle->reload();
        $this->assertSame((int)$quote->idpresupuesto, (int)$cycle->quote_id);
        $this->assertSame(ServiceRenewalCycle::STATUS_QUOTE_CREATED, $cycle->status);
        $this->assertNotEmpty($cycle->quote_created_at);
    }

    public function testScheduledDocumentsUseTheSubscriptionCompany(): void
    {
        $company = $this->makeCompany();
        $owner = (int)$company->idempresa;
        $this->assertNotSame((int)Empresas::default()->idempresa, $owner);
        foreach (['quote', 'delivery_note'] as $type) {
            [$renewal, $cycle] = $this->makeRenewalWithCycle($owner);
            $renewal->document_type = $type;
            $this->assertTrue($renewal->save());
            $renewal = ServiceRenewal::find($renewal->id);
            $document = (new QuoteGenerator())->generate($renewal, $cycle);
            $this->assertNotNull($document, (string)$cycle->last_error);
            $this->cleanup[] = $document;
            $document->reload();
            $this->assertSame($owner, (int)$document->idempresa);
            $this->assertSame($owner, (int)Almacenes::get($document->codalmacen)->idempresa);
            $this->assertSame($owner, (int)FormasPago::get($document->codpago)->idempresa);
            $this->assertSame($owner, (int)Ejercicio::find($document->codejercicio)->idempresa);
            $data = (new NotificationService())->buildPlaceholders($renewal, $cycle, $document);
            $this->assertSame($company->nombre, $data['company_name']);
            $renewal->idempresa = Empresas::default()->idempresa;
            $this->assertFalse($renewal->save());
            $this->assertSame($owner, (int)ServiceRenewal::find($renewal->id)->idempresa);
        }
    }

    public function testUsesPriceOverrideWhenDefined(): void
    {
        [$renewal, $cycle] = $this->makeRenewalWithCycle();
        $renewal->price_override = 12.34;
        $this->assertTrue($renewal->save());

        $quote = (new QuoteGenerator())->generate($renewal, $cycle);
        $this->assertNotNull($quote);
        $this->cleanup[] = $quote;

        $lines = $quote->getLines();
        $this->assertEqualsWithDelta(12.34, $lines[0]->pvpunitario, 0.001);
    }

    public function testAmbiguousPaymentMethodLeavesNoDocument(): void
    {
        $company = $this->makeCompany();
        $method = new FormaPago();
        $method->codpago = $method->newCode();
        $method->idempresa = $company->idempresa;
        $method->activa = true;
        $method->descripcion = 'Second option';
        self::assertTrue($method->save());
        $this->cleanup[] = $method;
        [$renewal, $cycle] = $this->makeRenewalWithCycle((int)$company->idempresa);
        $before = PresupuestoCliente::count();
        self::assertNull((new QuoteGenerator())->generate($renewal, $cycle));
        $cycle->reload();
        self::assertSame(ServiceRenewalCycle::STATUS_FAILED, $cycle->status);
        self::assertStringContainsString('payment method', $cycle->last_error);
        self::assertNull($cycle->quote_id);
        self::assertSame($before, PresupuestoCliente::count());
    }

    public function testCallerCanRollbackTheDocumentAndItsLink(): void
    {
        [$renewal, $cycle] = $this->makeRenewalWithCycle();
        $db = new DataBase();
        self::assertTrue($db->beginTransaction());
        try {
            $quote = (new QuoteGenerator())->generate($renewal, $cycle);
            self::assertNotNull($quote, (string)$cycle->last_error);
            self::assertTrue($db->inTransaction());
        } finally {
            if ($db->inTransaction()) {
                $db->rollback();
            }
        }
        self::assertNull(PresupuestoCliente::find($quote->id()));
        $cycle->reload();
        self::assertNull($cycle->quote_id);
    }

    public function testDoesNotGenerateTwoQuotesForTheSameCycle(): void
    {
        [$renewal, $cycle] = $this->makeRenewalWithCycle();
        $generator = new QuoteGenerator();

        $first = $generator->generate($renewal, $cycle);
        $this->assertNotNull($first);
        $this->cleanup[] = $first;

        $cycle->reload();
        $second = $generator->generate($renewal, $cycle);
        $this->assertNotNull($second);
        $this->assertSame((int)$first->idpresupuesto, (int)$second->idpresupuesto);

        $count = PresupuestoCliente::count([Where::eq('codcliente', $renewal->codcustomer)]);
        $this->assertSame(1, $count, 'A repeated execution must not create another quote');
    }

    public function testStaleCycleInstanceReusesTheQuoteFoundUnderLock(): void
    {
        [$renewal, $cycle] = $this->makeRenewalWithCycle();
        $generator = new QuoteGenerator();

        // instancia cargada antes de generar: quote_id vacío en memoria aunque
        // la fila de la base de datos lo tendrá tras la primera generación.
        // Simula al perdedor de una carrera entre dos procesos paralelos
        $stale = new ServiceRenewalCycle();
        $stale->load((string)$cycle->id);
        $this->assertEmpty($stale->quote_id);

        $first = $generator->generate($renewal, $cycle);
        $this->assertNotNull($first);
        $this->cleanup[] = $first;

        // el atajo del principio no dispara (la memoria sigue vacía): la
        // garantía real es la relectura de quote_id bajo el bloqueo de fila
        $second = $generator->generate($renewal, $stale);
        $this->assertNotNull($second);
        $this->assertSame((int)$first->idpresupuesto, (int)$second->idpresupuesto);

        $this->assertSame(
            1,
            PresupuestoCliente::count([Where::eq('codcliente', $renewal->codcustomer)]),
            'The race loser must reuse the winner quote, not create another one'
        );
    }

    /** @return array{0: ServiceRenewal, 1: ServiceRenewalCycle} */
    private function makeRenewalWithCycle(?int $company = null): array
    {
        $customer = $this->makeCustomer('Quote Test Customer');
        $product = $this->makeServiceProduct('Quote test product', 25.0);

        $renewal = new ServiceRenewal();
        if (null !== $company) {
            $renewal->idempresa = $company;
        }
        $renewal->codcustomer = $customer->codcliente;
        $renewal->idproduct = $product->idproducto;
        $renewal->service_identifier = 'quote-' . substr(uniqid('', true), -8) . '.example.com';
        $renewal->provider_name = 'Test Provider';
        $renewal->expiration_date = '2026-09-15';
        $renewal->period_months = 12;
        $this->assertTrue($renewal->save());
        $this->cleanup[] = $renewal;

        $cycle = (new RenewalCycleService())->getOrCreate($renewal);
        $this->assertNotNull($cycle);
        $this->cleanup[] = $cycle;

        return [$renewal, $cycle];
    }
}
