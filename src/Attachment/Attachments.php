<?php

declare(strict_types=1);

namespace App\Attachment;

use App\Workspace\PathRefused;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Uid\Uuid;

/**
 * The files of the current turn's scope (WorkspaceScope: the worker, an eval trial) as attachments: described once
 * when the turn starts (type read from the content, SHA-256, a PDF's pages), read again at each call.
 */
final readonly class Attachments
{
    public function __construct(
        private Workspace $workspace,
        private WorkspaceScope $scope,
        private Filesystem $filesystem,
        private PdfPages $pages,
    ) {
    }

    /**
     * The photos and PDFs among the files joined to a question; any other file, or one gone meanwhile, is left out
     * (the question names it anyway).
     *
     * @param list<string> $paths as the model sees them ("scratch/cours.jpg")
     *
     * @return list<Attachment>
     */
    public function describe(array $paths): array
    {
        $conversation = $this->scope->conversationId();
        if (!$conversation instanceof Uuid) {
            return [];
        }

        $attachments = [];
        foreach ($paths as $path) {
            $file = $this->file($path);
            $type = null === $file ? null : MimeTypes::getDefault()->guessMimeType($file);
            $kind = null === $type ? null : Attachment::kindOf($type);
            if (in_array(null, [$file, $type, $kind], true)) {
                continue;
            }
            $attachments[] = new Attachment(
                $path,
                $type,
                hash('sha256', $this->filesystem->readFile($file)),
                Attachment::PDF === $kind ? $this->pages->count($conversation, $path) : null,
            );
        }

        return $attachments;
    }

    /**
     * The attachment's bytes, as it was sent; null when the file is gone or changed since.
     */
    public function read(Attachment $attachment): ?string
    {
        $file = $this->file($attachment->path);
        if (null === $file) {
            return null;
        }
        try {
            $bytes = $this->filesystem->readFile($file);
        } catch (IOException) {
            return null;
        }

        return hash_equals($attachment->sha256, hash('sha256', $bytes)) ? $bytes : null;
    }

    /**
     * What a call shows the model (Attachment::latest()): the latest attachments of the kinds it reads whose file is
     * still the one sent, with their bytes. Shared by AttachmentsInputProcessor and the guards that depend on it.
     *
     * @param list<MessageInterface> $messages
     * @param list<string>           $kinds    ReadableKinds
     *
     * @return array<int, list<AttachmentContent>> message position => its attachments, without cache point
     */
    public function latestSent(array $messages, array $kinds): array
    {
        if ([] === $kinds) {
            return [];
        }

        $bytes = [];
        $sent = Attachment::latest($messages, function (Attachment $attachment) use ($kinds, &$bytes): bool {
            $read = \in_array($attachment->kind(), $kinds, true) ? $this->read($attachment) : null;
            if (null === $read) {
                return false;
            }
            $bytes[$attachment->path."\0".$attachment->sha256] = $read;

            return true;
        });

        return array_map(
            static fn (array $attachments): array => array_map(
                static fn (Attachment $attachment): AttachmentContent => new AttachmentContent($attachment, $bytes[$attachment->path."\0".$attachment->sha256]),
                $attachments,
            ),
            $sent,
        );
    }

    /**
     * Absolute path of a regular file of the scope, through PathGuard like the files panel: no "../", no link out,
     * no other conversation.
     */
    private function file(string $path): ?string
    {
        try {
            $file = $this->workspace->scopeGuard()->resolve($path);
        } catch (PathRefused) {
            return null;
        }

        return is_file($file) ? $file : null;
    }
}
