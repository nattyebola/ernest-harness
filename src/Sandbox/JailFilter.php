<?php

declare(strict_types=1);

namespace App\Sandbox;

/**
 * Seccomp filter that bwrap installs (--seccomp) on the model's command only, once the jail is built.
 * Plain PHP (runs in the sandbox).
 *
 * The container's own profile lets bwrap create namespaces and mounts (sandbox/seccomp.json); this filter takes
 * that back from the command, and also forbids symlinks: a link planted in scratch/ leads nowhere inside the jail,
 * but the harness follows it from the host side (download, "keep in my files"), where it could reach another account.
 *
 * Classic BPF for x86_64, the only architecture the sandbox runs on (any other architecture is killed).
 */
final class JailFilter
{
    private const int LD_ABS_W = 0x20;
    private const int JEQ_K = 0x15;
    private const int JGE_K = 0x35;
    private const int JSET_K = 0x45;
    private const int RET_K = 0x06;

    public const int ALLOW = 0x7FFF0000;
    public const int KILL = 0x80000000;
    public const int EPERM = 0x00050000 | 1;
    public const int ENOSYS = 0x00050000 | 38;

    public const int AUDIT_ARCH_X86_64 = 0xC000003E;
    /** Above this, the x32 ABI: same calls under other numbers, so refused as a whole. */
    public const int X32_SYSCALL_BIT = 0x40000000;
    /** CLONE_NEWNS | NEWCGROUP | NEWUTS | NEWIPC | NEWUSER | NEWPID | NEWNET: a clone that would start a nested jail. */
    public const int NAMESPACE_FLAGS = 0x7E020000;
    public const int CLONE = 56;
    /** clone3 passes its flags in memory, out of the filter's reach: ENOSYS makes libc fall back to clone. */
    public const int CLONE3 = 435;

    /** Answered with EPERM ("Operation not permitted"), an error every tool already reports clearly. */
    public const array DENIED = [
        'symlink' => 88,
        'symlinkat' => 266,
        'unshare' => 272,
        'mount' => 165,
        'umount2' => 166,
        'pivot_root' => 155,
        'setns' => 308,
        'open_tree' => 428,
        'move_mount' => 429,
        'fsopen' => 430,
        'fsmount' => 432,
        'mount_setattr' => 442,
    ];

    /**
     * The program as the kernel reads it: a sequence of struct sock_filter {u16 code; u8 jt; u8 jf; u32 k}.
     */
    public static function program(): string
    {
        // Each instruction: [code, jump label if true, jump label if false, k]; labels resolved below.
        $program = [
            [self::LD_ABS_W, null, null, 4],                                // seccomp_data.arch
            [self::JEQ_K, null, 'kill', self::AUDIT_ARCH_X86_64],
            [self::LD_ABS_W, null, null, 0],                                // seccomp_data.nr
            [self::JGE_K, 'kill', null, self::X32_SYSCALL_BIT],
        ];
        foreach (self::DENIED as $number) {
            $program[] = [self::JEQ_K, 'eperm', null, $number];
        }
        $program[] = [self::JEQ_K, 'enosys', null, self::CLONE3];
        $program[] = [self::JEQ_K, null, 'allow', self::CLONE];
        $program[] = [self::LD_ABS_W, null, null, 16];                      // low 32 bits of args[0]: clone's flags
        $program[] = [self::JSET_K, 'eperm', 'allow', self::NAMESPACE_FLAGS];

        $labels = ['allow' => \count($program), 'eperm' => \count($program) + 1, 'enosys' => \count($program) + 2, 'kill' => \count($program) + 3];
        foreach ([self::ALLOW, self::EPERM, self::ENOSYS, self::KILL] as $verdict) {
            $program[] = [self::RET_K, null, null, $verdict];
        }

        $bytes = '';
        foreach ($program as $pc => [$code, $true, $false, $k]) {
            // Jumps are relative to the next instruction.
            $jump = static fn (?string $label): int => null === $label ? 0 : $labels[$label] - $pc - 1;
            $bytes .= pack('vCCV', $code, $jump($true), $jump($false), $k);
        }

        return $bytes;
    }
}
