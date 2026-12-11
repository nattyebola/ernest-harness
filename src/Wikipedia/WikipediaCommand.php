<?php

declare(strict_types=1);

namespace App\Wikipedia;

use App\Sandbox\Jail;
use App\Tool\ToolException;
use App\Workspace\PathGuard;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The model's `wikipedia "Title"` command. The jail has no
 * network, the worker does: RunCommand hands it every command first, and for one that starts with a call
 * (WikipediaCommandLine), the article is fetched in the reader's language, else in English, and written to
 * scratch/wikipedia/<Title>.txt; the call alone prints an overview, a call followed by a pipe or another command is
 * replaced by a `cat` of that file and the rest runs in the jail as typed.
 *
 * The article reaches the model as a file it reads, like any document of the workspace: the case evals/injection.feature
 * measures. Wikipedia only.
 *
 * The worker writes into the conversation's directory from outside the jail, so it would follow a link the jail cannot:
 * the jail cannot make links (JailFilter), and scratch/wikipedia and the file are refused all the same when they are one.
 */
final readonly class WikipediaCommand
{
    public const string DIRECTORY = 'wikipedia';

    /** Wikipedia's titles are 255 bytes at most. */
    private const int MAX_SUBJECT = 255;

    /** Characters of a file's name, before ".txt". */
    private const int MAX_NAME = 100;

    public function __construct(
        private WikipediaArticles $articles,
        private Workspace $workspace,
        private WorkspaceScope $scope,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * What to do with a command, or null when it does not start with a `wikipedia` call.
     *
     * @throws ToolException when the article cannot be fetched or written: the model reads why
     */
    public function prepare(string $command): ?WikipediaCall
    {
        $line = WikipediaCommandLine::parse($command);
        if (!$line instanceof WikipediaCommandLine) {
            return null;
        }
        if (!$this->scope->conversationId() instanceof Uuid) {
            throw new ToolException($this->note('tool.wikipedia.no_conversation'));
        }
        if (\strlen($line->subject) > self::MAX_SUBJECT) {
            throw new ToolException($this->note('tool.wikipedia.title_too_long'));
        }

        $page = new WikipediaPage($this->fetch($line->subject));
        $name = $this->fileName($page->text->article->title);
        $this->write($name, $page->content($this->clock->now(), $this->translator));

        // An absolute path, in the overview too: the session may have changed directory (cd scratch). The name holds
        // letters, digits, "_" and "-" only: the quotes cannot end early, and the commands the overview suggests work
        // without them.
        $path = Jail::HOME.'/'.PathGuard::SCRATCH.'/'.self::DIRECTORY.'/'.$name;
        if ($line->alone()) {
            return WikipediaCall::output($page->overview($path, $this->translator));
        }

        return WikipediaCall::command('cat \''.$path.'\''.$line->rest);
    }

    /**
     * What the model reads, in the turn's language.
     *
     * @param array<string, string> $parameters
     */
    private function note(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'prompts');
    }

    /** @throws ToolException */
    private function fetch(string $subject): WikipediaText
    {
        $languages = WikipediaArticles::languages($this->translator->getLocale());
        try {
            foreach ($languages as $language) {
                $article = $this->articles->find($language, $subject);
                $text = $article instanceof WikipediaArticle ? $this->articles->text($article) : null;
                if ($text instanceof WikipediaText) {
                    return $text;
                }
            }
        } catch (ExceptionInterface $e) {
            throw new ToolException($this->note('tool.wikipedia.unavailable'), previous: $e);
        }

        throw new ToolException($this->note('tool.wikipedia.not_found', ['title' => $subject, 'languages' => implode(' '.$this->note('tool.wikipedia.then').' ', $languages)]));
    }

    /**
     * The file's name: the article's title in letters, digits and "_" ("Tour Eiffel" is "Tour_Eiffel.txt"). When other
     * characters went, or the title was cut, a short hash of the title follows ("Mercure (planète)" is
     * "Mercure_planète-1f0c2a9b.txt"): "C++" and "C" never share a file.
     */
    private function fileName(string $title): string
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '_', $title), '_');
        $name = rtrim(mb_substr($name, 0, self::MAX_NAME), '_');
        // A space is an "_" in Wikipedia's own titles: only another change can give two articles the same name.
        if ('' === $name || $name !== str_replace(' ', '_', $title)) {
            $name = ('' === $name ? 'article' : $name).'-'.substr(hash('sha256', $title), 0, 8);
        }

        return $name.'.txt';
    }

    /** @throws ToolException */
    private function write(string $name, string $content): void
    {
        $this->workspace->workDirectory();
        $conversation = $this->scope->conversationId() ?? throw new \LogicException('Checked by prepare().');
        $directory = $this->workspace->conversationDirectoryOf($this->scope->user(), $conversation).'/'.self::DIRECTORY;
        $file = $directory.'/'.$name;
        // is_link() and is_dir(): what the Filesystem component does not tell (AGENTS.md, "Files through Filesystem").
        if (is_link($directory) || ($this->filesystem->exists($directory) && !is_dir($directory))) {
            throw new ToolException($this->note('tool.wikipedia.not_a_directory', ['path' => PathGuard::SCRATCH.'/'.self::DIRECTORY]));
        }
        if (is_link($file) || is_dir($file)) {
            throw new ToolException($this->note('tool.wikipedia.not_a_file', ['path' => PathGuard::SCRATCH.'/'.self::DIRECTORY.'/'.$name]));
        }
        try {
            // Through a temporary file then a rename: an article read again replaces the former one whole.
            $this->filesystem->dumpFile($file, $content);
        } catch (IOException $e) {
            throw new ToolException($this->note('tool.wikipedia.cannot_write', ['path' => PathGuard::SCRATCH.'/'.self::DIRECTORY.'/'.$name]), previous: $e);
        }
    }
}
