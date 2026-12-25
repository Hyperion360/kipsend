<?php // app/src/Mail/SendServiceFactory.php
namespace App\Mail;
use App\Mail\Content\ScorerFactory;
use App\Provider\Acs\AcsTransport;
use App\Provider\ProviderConfig;
use Kip\Database;

/** Builds the SendService public/index.php registers: the parts the container cannot inject come from config. */
final class SendServiceFactory
{
    /** @param object $c the container; $kipsend is the 'kipsend' config array */
    public static function make(object $c, array $kipsend): SendService
    {
        $p = $c->make(ProviderConfig::class);
        $acs = $p->name === 'acs' ? new AcsTransport($p->acsEndpoint ?? '', $p->acsAccessKey ?? '', null) : null;
        return new SendService(
            $c->make(Database::class), $c->make(Suppressions::class), $c->make(Sendmail::class),
            $c->make(RecipientDomains::class), (int) ($kipsend['recipient_hourly_cap'] ?? 5),
            $c->make(UnsubscribeTokens::class), null,
            ScorerFactory::make($kipsend['content_scorer'] ?? null, $kipsend),
            null,
            $p,
            $acs,
            $acs !== null ? $c->make(\App\Mail\Bounce\LogProcessor::class) : null,
            (bool) ($kipsend['attachments'] ?? false),
        );
    }
}
