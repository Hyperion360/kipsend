<?php // tests/FakeSendmailTest.php

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/** The dev stand-in for sendmail. The dev server runs it with public/ as the working directory. */
final class FakeSendmailTest extends TestCase
{
    public function test_saves_beside_the_code_and_not_in_the_folder_it_was_started_from(): void
    {
        $root = sys_get_temp_dir() . '/kipsend-fake-sendmail-' . bin2hex(random_bytes(6));
        mkdir("$root/bin", 0700, true);
        mkdir("$root/public");
        copy(__DIR__ . '/../bin/fake-sendmail', "$root/bin/fake-sendmail");

        $proc = proc_open(['sh', "$root/bin/fake-sendmail", '-f', 'a@x.test'], [0 => ['pipe', 'r']], $pipes, "$root/public", ['PATH' => '/usr/bin:/bin']);
        fwrite($pipes[0], "Subject: hi\n");
        fclose($pipes[0]);
        $this->assertSame(0, proc_close($proc));

        $saved = glob("$root/spool/*.eml");
        $this->assertCount(1, $saved);
        $this->assertSame("X-Envelope: -f a@x.test\nSubject: hi\n", file_get_contents($saved[0]));
        $this->assertDirectoryDoesNotExist("$root/public/spool");

        unlink($saved[0]);
        foreach (['spool', 'public', 'bin/fake-sendmail', 'bin', ''] as $p) is_file("$root/$p") ? unlink("$root/$p") : rmdir("$root/$p");
    }
}
