<?php
declare(strict_types=1);

namespace TA\Broker;

use TA\Data\OandaClient;
use TA\Settings;

final class BrokerFactory
{
    public static function make(): Broker
    {
        if (Settings::get('mode') === 'exness') {
            return new ExnessBroker();
        }
        if (Settings::get('mode') === 'mt5') {
            return new Mt5Broker();
        }
        if (Settings::get('mode') === 'oanda') {
            if (!OandaClient::configured()) {
                throw new \RuntimeException('Mode is OANDA but oanda.token / oanda.account_id are not set in config/config.php');
            }
            return new OandaBroker();
        }
        return new PaperBroker();
    }
}
