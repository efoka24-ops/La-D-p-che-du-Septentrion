<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Common\Config;
use App\Common\Features;
use PHPUnit\Framework\TestCase;

final class ConfigFeaturesTest extends TestCase
{
    public function testReadsEnvFileWithQuotesAndComments(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "# commentaire\nDB_NAME=\"journal\"\nFEATURES_V2=oui\nAPP_TEST_PORT=8080\n\nLIGNE SANS EGAL\n");
        try {
            $config = Config::fromFile($file);
        } finally {
            unlink($file);
        }

        self::assertSame('journal', $config->get('DB_NAME'));
        self::assertTrue($config->bool('FEATURES_V2'));
        self::assertSame(8080, $config->int('APP_TEST_PORT'));
        self::assertSame('défaut', $config->get('ABSENTE', 'défaut'));
    }

    public function testMilestones(): void
    {
        self::assertTrue((new Features())->enabled(Features::MVP));
        self::assertFalse((new Features())->enabled(Features::V2));
        self::assertTrue((new Features(v2: true))->enabled(Features::V2));
        self::assertFalse((new Features(v2: false, v3: true))->enabled(Features::V3), 'la V3 suppose la V2');
        self::assertTrue((new Features(v2: true, v3: true))->enabled(Features::V3));
        self::assertFalse((new Features(true, true))->enabled('v9'));
    }
}
