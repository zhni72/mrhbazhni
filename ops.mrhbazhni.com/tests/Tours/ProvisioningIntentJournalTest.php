<?php

declare(strict_types=1);

namespace App\Tests\Tours;

use App\Tours\Api\{TourResponseMapper, ToursApiException};
use App\Tours\Http\{FileProvisioningIntentJournal, HttpToursConfiguration};
use PHPUnit\Framework\TestCase;

final class ProvisioningIntentJournalTest extends TestCase
{
    public function testIdentityIsPersistedBeforeIOAndReusedAcrossObjects(): void
    {
        $dir = sys_get_temp_dir().'/ops-intent-'.bin2hex(random_bytes(6)); mkdir($dir,0700);
        $config = new HttpToursConfiguration('test','1','http://api-3a4-provider:8080',getenv('MRHBA_API_TOKEN'),intentDirectory:$dir);
        $tour = (new TourResponseMapper())->tour(ApiContractFixture::tour());
        try {
            $first = (new FileProvisioningIntentJournal($config))->withIntent('actor', $tour, function ($command,$created) use ($dir): string {
                self::assertTrue($created); self::assertCount(1,glob($dir.'/*.json'));
                $record = json_decode(file_get_contents(glob($dir.'/*.json')[0]),true,flags:JSON_THROW_ON_ERROR);
                self::assertSame($command->operationId,$record['operation_id']);
                self::assertFalse(str_contains(json_encode($record),getenv('MRHBA_API_TOKEN')));
                return $command->operationId;
            });
            $second = (new FileProvisioningIntentJournal($config))->withIntent('actor', $tour, function ($command,$created): string {
                self::assertFalse($created); return $command->operationId;
            });
            self::assertSame($first,$second);
            file_put_contents(glob($dir.'/*.json')[0], '');
            $called = false;
            try {
                (new FileProvisioningIntentJournal($config))->withIntent('actor',$tour,function () use (&$called): void {$called=true;});
                self::fail();
            } catch (ToursApiException) { self::assertFalse($called); }
            self::assertCount(1,glob($dir.'/*.json'));
        } finally { foreach(glob($dir.'/*') as $file) unlink($file); rmdir($dir); }
    }
}
