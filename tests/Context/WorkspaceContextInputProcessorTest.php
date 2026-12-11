<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\MessageText;
use App\Context\WorkspaceContextInputProcessor;
use App\Tests\Isolation\TestFiles;
use App\Tests\TestTranslator;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

final class WorkspaceContextInputProcessorTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = TestFiles::directory().'/harness-workdir';
        new Filesystem()->mkdir($this->base);
    }

    public function testTellsTheModelWhereItsWorkDirectoryIs(): void
    {
        $scope = new WorkspaceScope();
        $id = Uuid::v7();
        $scope->enter(null, $id);
        $conversation = new MessageBag(Message::ofUser('Écris un script'));
        $input = new Input('qwen3:14b', $conversation);

        new WorkspaceContextInputProcessor(new Workspace($this->base, $scope), TestTranslator::create('fr'))->processInput($input);

        self::assertStringContainsString('scratch/ (scripts', MessageText::of($input->getMessageBag()->getMessages()[0]));
        self::assertDirectoryExists($this->base.'/_shared/conversations/'.$id->toRfc4122(), 'The directory exists as soon as it is announced.');
        self::assertSame('Écris un script', MessageText::of($conversation->getMessages()[0]), 'The stored history stays raw.');
    }

    public function testNothingOutsideAConversation(): void
    {
        $input = new Input('qwen3:14b', new MessageBag(Message::ofUser('Bonjour')));

        new WorkspaceContextInputProcessor(new Workspace($this->base, new WorkspaceScope()), TestTranslator::create('fr'))->processInput($input);

        self::assertSame('Bonjour', MessageText::of($input->getMessageBag()->getMessages()[0]));
    }
}
