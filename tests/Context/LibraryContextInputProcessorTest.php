<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\LibraryContextInputProcessor;
use App\Context\MessageText;
use App\Tests\Isolation\TestFiles;
use App\Tests\TestTranslator;
use App\Workspace\Library;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Filesystem\Filesystem;

final class LibraryContextInputProcessorTest extends TestCase
{
    public function testTheModelIsToldWhichDocumentsItCanReadOnlyWhenThereAreSome(): void
    {
        $base = TestFiles::directory().'/harness-library';
        new Filesystem()->mkdir($base);
        $scope = new WorkspaceScope();
        $processor = new LibraryContextInputProcessor(new Library(new Workspace($base, $scope), $scope, $base.'/absent'), TestTranslator::create('fr'));
        $conversation = new MessageBag(Message::ofUser('Un exercice de maths ?'));

        $input = new Input('qwen3:14b', $conversation);
        $processor->processInput($input);
        self::assertSame('Un exercice de maths ?', MessageText::of($input->getMessageBag()->getMessages()[0]), 'An empty library changes nothing.');

        new Filesystem()->dumpFile($base.'/_library/programmes/cycle-3.md', 'x');
        $processor->processInput($input);
        $sent = MessageText::of($input->getMessageBag()->getMessages()[0]);
        self::assertStringContainsString('[Bibliothèque : ', $sent);
        self::assertStringContainsString("\n/library/admin/programmes/cycle-3.md]", $sent);
        self::assertSame('Un exercice de maths ?', MessageText::of($conversation->getMessages()[0]), 'The stored history stays raw.');
    }
}
