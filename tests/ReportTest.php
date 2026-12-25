<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\Report;
use WP_UnitTestCase;

class ReportTest extends WP_UnitTestCase
{
    public function test_counts_failures_and_csv(): void
    {
        $report = new Report;
        $report->add('created', 'A, "quoted"');
        $report->add('created', '=1+1');
        $this->assertFalse($report->hasFailures());
        $report->add('failed page', 'C', 'Reason');

        $this->assertTrue($report->hasFailures());
        $this->assertSame(['created' => 2, 'failed page' => 1], $report->counts());

        $path = wp_tempnam();
        $report->writeCsv($path);
        $this->assertSame("kind,subject,detail\ncreated,\"A, \"\"quoted\"\"\",\ncreated,'=1+1,\n\"failed page\",C,Reason\n", file_get_contents($path));
        unlink($path);
    }
}
