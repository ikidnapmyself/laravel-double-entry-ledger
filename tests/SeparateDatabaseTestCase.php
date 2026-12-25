<?php

namespace Ikidnapmyself\DoubleEntryLedger\Tests;

/**
 * The ledger on its own connection with prefixed tables. On SQLite that connection is a database of its own.
 */
abstract class SeparateDatabaseTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $default = $app['config']->get('database.default');
        $app['config']->set('database.connections.ledger', $app['config']->get("database.connections.{$default}"));
        $app['config']->set('ledger.database.connection', 'ledger');
        $app['config']->set('ledger.database.table_prefix', 'acct_');
    }
}
