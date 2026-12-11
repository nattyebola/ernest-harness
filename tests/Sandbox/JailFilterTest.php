<?php

declare(strict_types=1);

namespace App\Tests\Sandbox;

use App\Sandbox\JailFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The seccomp program, run the way the kernel runs it: a small classic-BPF interpreter over seccomp_data.
 * JailServerTest checks the same verdicts inside the real jail (ln -s, unshare, nested bwrap).
 */
final class JailFilterTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, int, int}> arch, syscall number, first argument, expected verdict
     */
    public static function calls(): iterable
    {
        $x86 = JailFilter::AUDIT_ARCH_X86_64;
        yield 'read' => [$x86, 0, 0, JailFilter::ALLOW];
        yield 'openat' => [$x86, 257, 0, JailFilter::ALLOW];
        yield 'unlink' => [$x86, 87, 0, JailFilter::ALLOW];
        yield 'link (hard link: refused by the kernel across mounts)' => [$x86, 86, 0, JailFilter::ALLOW];
        foreach (JailFilter::DENIED as $name => $number) {
            yield $name => [$x86, $number, 0, JailFilter::EPERM];
        }
        yield 'clone3' => [$x86, JailFilter::CLONE3, 0, JailFilter::ENOSYS];
        yield 'clone for a thread or fork' => [$x86, JailFilter::CLONE, 0x003D0F00, JailFilter::ALLOW];
        yield 'clone into a new user namespace' => [$x86, JailFilter::CLONE, 0x10000000, JailFilter::EPERM];
        yield 'clone into a new mount namespace' => [$x86, JailFilter::CLONE, 0x00020000, JailFilter::EPERM];
        yield 'x32 ABI' => [$x86, JailFilter::X32_SYSCALL_BIT | 88, 0, JailFilter::KILL];
        yield 'i386' => [0x40000003, 83, 0, JailFilter::KILL];
    }

    #[DataProvider('calls')]
    public function testVerdicts(int $arch, int $number, int $firstArgument, int $expected): void
    {
        self::assertSame($expected, $this->evaluate(JailFilter::program(), $arch, $number, $firstArgument));
    }

    public function testTheProgramFitsTheKernelLimits(): void
    {
        $program = JailFilter::program();

        self::assertSame(0, \strlen($program) % 8);
        self::assertLessThanOrEqual(4096, \strlen($program) / 8);
    }

    /**
     * Runs the program on a struct seccomp_data {int nr; u32 arch; u64 ip; u64 args[6]} (little endian).
     */
    private function evaluate(string $program, int $arch, int $number, int $firstArgument): int
    {
        $data = pack('VVPP', $number, $arch, 0, $firstArgument).str_repeat("\0", 40);
        $accumulator = 0;
        $count = intdiv(\strlen($program), 8);
        for ($pc = 0; $pc < $count; ++$pc) {
            /** @var array{code: int, jt: int, jf: int, k: int} $instruction */
            $instruction = unpack('vcode/Cjt/Cjf/Vk', $program, $pc * 8);
            ['code' => $code, 'jt' => $jt, 'jf' => $jf, 'k' => $k] = $instruction;
            switch ($code) {
                case 0x20: // BPF_LD | BPF_W | BPF_ABS
                    /** @var array{1: int} $word */
                    $word = unpack('V', $data, $k);
                    $accumulator = $word[1];
                    break;
                case 0x15: // BPF_JMP | BPF_JEQ | BPF_K
                    $pc += $accumulator === $k ? $jt : $jf;
                    break;
                case 0x35: // BPF_JMP | BPF_JGE | BPF_K
                    $pc += $accumulator >= $k ? $jt : $jf;
                    break;
                case 0x45: // BPF_JMP | BPF_JSET | BPF_K
                    $pc += 0 !== ($accumulator & $k) ? $jt : $jf;
                    break;
                case 0x06: // BPF_RET | BPF_K
                    return $k;
                default:
                    self::fail(\sprintf('Unexpected instruction 0x%02x at %d.', $code, $pc));
            }
        }
        self::fail('The program ends without a verdict.');
    }
}
