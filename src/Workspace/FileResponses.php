<?php

declare(strict_types=1);

namespace App\Workspace;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The responses that hand a workspace file to the browser, the same for a conversation's files, the "My files"
 * page and the library: nothing the browser could run on this site, with the user's session.
 */
final readonly class FileResponses
{
    public function __construct(
        private SluggerInterface $slugger,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * Always a download, never displayed by the browser: an .html or .svg written by the model would otherwise run its
     * JavaScript on this site.
     */
    public function download(string $file): BinaryFileResponse
    {
        return $this->send($file, 'application/octet-stream', ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    /**
     * An image shown in the page (the caller checked its type from the content: WorkspaceFiles::resolvePreview()).
     * The model may rewrite a file under the same name: the browser asks again each time (ETag, 304 if unchanged).
     *
     * @param array{file: string, type: string} $image
     */
    public function preview(array $image): BinaryFileResponse
    {
        $response = $this->send($image['file'], $image['type'], ResponseHeaderBag::DISPOSITION_INLINE);
        $response->setAutoEtag();
        $response->headers->addCacheControlDirective('no-cache');

        return $response;
    }

    /**
     * A zip streamed while it is built (ZipPlan), named after its folder, or after its place in the user's language
     * ("mes-fichiers.zip", "cette-conversation.zip").
     */
    public function zip(ZipPlan $plan): StreamedResponse
    {
        $name = $plan->name ?? $this->translator->trans(match ($plan->place) {
            PathGuard::SCRATCH => 'files.zip.scratch',
            ZipPlan::LIBRARY => 'files.zip.library',
            default => 'files.zip.account',
        });
        $response = new StreamedResponse($plan->stream(...));
        $response->headers->set('Content-Type', 'application/zip');
        $this->harden($response->headers);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $this->asciiName($name).'.zip'));
        $response->setPrivate();
        // Built as it is sent: no proxy buffering, no compression on top of the zip's own.
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    private function send(string $file, string $type, string $disposition): BinaryFileResponse
    {
        $response = new BinaryFileResponse($file, public: false);
        $response->headers->set('Content-Type', $type);
        $this->harden($response->headers);
        // The model may write any name (accents, spaces): an ASCII fallback for old clients.
        // A backslash is a valid character in a name on Linux, but HeaderUtils refuses it in a disposition.
        $name = str_replace('\\', '_', basename($file));
        $extension = pathinfo($name, \PATHINFO_EXTENSION);
        $fallback = $this->asciiName(pathinfo($name, \PATHINFO_FILENAME)).('' === $extension ? '' : '.'.$this->slugger->slug($extension)->toString());
        $response->setContentDisposition($disposition, $name, $fallback);

        return $response;
    }

    private function harden(ResponseHeaderBag $headers): void
    {
        $headers->set('X-Content-Type-Options', 'nosniff');
        // Opened on its own (new tab), the file still runs nothing.
        $headers->set('Content-Security-Policy', "sandbox; default-src 'none'");
    }

    private function asciiName(string $name): string
    {
        return $this->slugger->slug($name)->toString() ?: 'file';
    }
}
