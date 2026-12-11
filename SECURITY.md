# Security policy

## Reporting a vulnerability

Please report vulnerabilities **privately**, through GitHub's
[private vulnerability reporting](https://docs.github.com/en/code-security/security-advisories/guidance-on-reporting-and-writing-information-about-vulnerabilities/privately-reporting-a-security-vulnerability):
the repository's **Security** tab, then **Report a vulnerability**. Do not open a public issue, pull request or
discussion for it.

A useful report says:

- what an attacker can do, and who the attacker is (the model or a prompt injection, another account, a third-party
  site, anyone on the network);
- how to reproduce it: the commit, the setup (development, standalone or behind a proxy), the steps or a proof of
  concept with synthetic data only;
- what you think the cause is, if you know.

Ernest is maintained in spare time: reports are read and answered on a best-effort basis, without a guaranteed
delay. A fix is published once it is ready, with credit to the reporter unless they prefer otherwise.

## Supported versions

Ernest is young and has no releases yet: only the latest commit of the default branch is supported. Until version
1.0, an update may change data formats (see the [README](README.md)).

## Scope

In scope, among others:

- escaping the sandbox: a command reaching the network, a secret, another conversation's or another account's files,
  or the host (see [docs/architecture/sandbox.md](docs/architecture/sandbox.md));
- reading or acting on another account's conversations, files or settings;
- model output that makes the browser run code, load a resource from another origin, or leak data
  (see [docs/security.md](docs/security.md));
- CSRF, session or password reset flaws, a way around the rate limits or the token quotas.

Out of scope:

- a prompt injection that only changes what the model says or does inside its own jail: the jail is the boundary;
- an instance exposed without HTTPS, with default or leaked secrets, or otherwise configured against
  [docs/installation.md](docs/installation.md);
- vulnerabilities of third-party components (Symfony, FrankenPHP, gVisor, the vendored libraries of `assets/lib/`…):
  report them upstream; tell us if Ernest uses the component in a way that makes it exploitable.

How the protections work is described in [docs/security.md](docs/security.md).
