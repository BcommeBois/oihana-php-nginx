# Oihana PHP Nginx library - Change Log

All notable changes to this project will be documented in this file.

This project adheres to [Keep a Changelog](https://keepachangelog.com/en/1.0.0/)  
and follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---

## [Unreleased]

### Added

- **`NginxTrait::nginxConfigInstall()` writes a config only if nginx accepts it.**
  `nginxConfigCreate()` enables a file without asking nginx: a refused file stays enabled, nginx
  goes on serving its previous configuration so nothing shows, and its next restart fails, taking
  every site with it. The new method asks `nginx -t` first and writes nothing if nginx already
  refuses its configuration; keeps the previous file, and whether it was enabled; writes, enables
  and asks again; then reloads (unless `$reload` is false), or puts back what was there, asks once
  more, and throws saying what was put back and whether nginx accepts again. A write that fails
  puts back what was there too, then its exception goes on; the temporary copy of the previous
  file is removed in every case. Two protected helpers come with it: `nginxAccepts()`, `nginx -t`
  as a yes or a no, and `nginxConfigPutBack()`.
- **Reading a configuration**, where the library could only write one. Three helpers in
  `oihana\nginx\helpers`, taken from an application built on this library and with nothing of
  that application left in them:
  - `nginxStatements()` splits a configuration into its instructions, one per entry, each keeping
    its `;`, `{` or `}`. Comments are dropped and blanks folded, so two files nginx reads the same
    way — a brace on its own line or not, any indentation, `x ;` or `x;` — give the same list.
    Quotes are honoured: a `#`, a `;` or a brace inside them belongs to the value. Three things
    nginx reads differently are documented rather than followed: a `#` inside a word, and
    `${name}` and `\;` outside quotes.
  - `vhostAcmeRoot()` reads the `root` of a vhost's `location ^~ /.well-known/acme-challenge/`
    block: the directory `certbot --webroot` has to write into. The server's `root`, and one in a
    nested block, do not count.
  - `vhostCertificateName()` reads the name of the certbot certificate a vhost serves, from its
    `ssl_certificate` path under certbot's `live` directory (`/etc/letsencrypt/live` by default,
    a parameter otherwise). The name certbot gave a certificate is not always the site's.
- **Reference configurations** in `config/nginx/`: an `nginx.conf`, and snippets for compression
  types, hidden files, `robots.txt`, static assets (fonts, images, media, service worker) and
  WordPress (headers, cache map, security rules for plugins, themes, uploads and sensitive files,
  static files, Yoast SEO). They are files to read and copy, not loaded by any code.
- **Tests for `NginxTrait`**, which had none. A test class uses the trait with `system()`,
  `makeFile()`, `deleteFile()`, `info()` and `warning()` replaced by recorders: nothing is run, no
  sudo, nothing written outside a temporary directory. They hold the commands each method asks
  for, the paths, when `sudo` applies, the messages, and the refusal of a missing
  `sites-available` or `sites-enabled`. The line choosing between `brew` and `systemctl` counts as
  covered, but only the branch of the machine running the tests is exercised.
- **`composer coverage` and `composer coverage:md`**, as in `oihana/php-files`: an HTML report and
  a Markdown summary in `build/coverage/`. The library is covered in full, every line of `src/`.

### Changed

- **Dependencies follow the split of `oihana/php-system`** into focused packages: the constants
  traits come from `oihana/php-reflect` (namespace `oihana\reflect`, formerly
  `oihana\reflections`), the enums from `oihana/php-enums`, and `isMac()` from `oihana/php-core`
  (`oihana\core\env\isMac`, formerly `oihana\files\isMac`). `oihana/php-exceptions` is required.
  The `oihana/php-system` requirement itself is dropped: nothing here uses it any more.
  `minimum-stability: dev` with `prefer-stable: true` lets the split packages pulled in through
  `oihana/php-commands` resolve now that they carry stable tags. No public API changes.
- `composer.lock` is no longer committed, as for a library.
- `NginxTrait`: its members follow the house order — the traits it uses, the constants (public,
  then protected), the property, the public methods alphabetically, then the protected one.
  `initializeNginxOptions()`'s documentation described options for a WordPress install; it now
  describes the `nginx` options it reads. No behaviour changes.
- `redirectBlock()`'s `@example` showed a `rewrite … permanent` form the function no longer
  emits; it now shows the `return 301` block it produces.
- `.gitignore` leaves out `/build/`, `.phpunit.cache` and `.phpunit.result.cache`: a coverage run
  left its cache as a new file.

- The command lines carry each value between single quotes, as `oihana/php-files` now writes
  them: `nginx -c '/etc/nginx/nginx.conf' -q -t`. A value reaches nginx exactly as it was set,
  and the shell no longer runs a command written between backquotes: `NginxOptions::$global`
  says so, since nginx's own manual shows `-g` with one. The test of the line written changes.
- The documentation of `nginxRestart()`, `nginxStart()` and `nginxStop()` was copied from
  `nginxReload()`'s, and spoke of workers and configurations; each now names the command it runs,
  `systemctl` or `brew services`. `nginxReload()` says that on macOS it restarts: `brew services`
  has no reload. The README no longer announces signals sent to nginx, which no method does; it
  says how `NginxOptions` is written on a command line, and what `sudo` and `dir` mean.
- `nginxConfigCreate()` says it does not ask nginx, and points to `nginxConfigInstall()`. The README
  lists the methods of `NginxTrait`, and no longer names `mikey179/vfsstream`, gone from
  `require-dev`.
- The tests run on PHPUnit 13 (`^13`, was `^12`). `phpunit.xml` speaks the 13.4 schema:
  `recordTestRunHistory="false"` replaces `cacheResult="false"`, and `resolveDependencies="true"`
  replaces `executionOrder="depends,defects"`, removed in PHPUnit 14. `mikey179/vfsstream` leaves
  `require-dev`: no test used it. No test changes; coverage stays at 100 %.

### Fixed

- **The file message says whether a file was replaced.** With `verbose`, `nginxConfigCreate()`
  said `The nginx config file "…" is created.` over a file that was already there, and that it
  replaced — `nginxConfigInstall()` included, which writes through it. It now looks before writing,
  and says `The nginx config file "…" is rewritten.` when the file existed. The commands asked for
  and the code returned are the same.
- **The link messages say what happened to the link.** With `verbose`, `nginxConfigCreate()` said
  `The nginx config symlink "…" is created.` when the link was already there and nothing was
  created: it was repeating the result of writing the file. `nginxConfigDelete()` did the same
  when there was no link: `… is removed.` They now say
  `The nginx config symlink "…" is already in place.` and
  `There is no nginx config symlink "…" to remove.` The other messages, the commands asked for and
  the code returned are the same.
- **A failure is said to be an exception, and the messages that could never show are gone.**
  `system()` and `makeFile()` of `oihana/php-commands` throw a `RuntimeException`, carrying the
  shell's code, as soon as a command fails: the methods of `NginxTrait` return 0 or throw, never
  another code. Yet `nginxConfigCreate()` and `nginxConfigDelete()` read the code to print four
  `[!] Failed to …` warnings that could never show, and `nginxTest()` said it returned nginx's exit
  status. The warnings are gone; the seven methods that run a command say `@throws
  RuntimeException`, and that the code they return is always 0. What they do is the same: a file
  that cannot be written throws before its link is made, a file that cannot be removed throws
  before its link is touched. The test recorder now throws for a failure, as the real `system()`
  does, where it returned the code; the six tests that leaned on a returned code read the exception
  instead, and the four service commands have one more case each.
- **A link that leads to another file is refused, not said to be in place.** `nginxConfigCreate()`
  only asked whether a link of the config's name existed in `sites-enabled`, never where it led.
  One leading to another file left nginx reading that file: the new config was written, said
  `already in place`, and never read — and `nginxConfigInstall()` had `nginx -t` test the other
  file, accept it, and reload. `nginxConfigDelete()` removed such a link, turning the other file's
  site off. All three now refuse it with a `RuntimeException` that says where the link leads,
  before anything is written, removed or asked of nginx. The link is not replaced: someone put it
  there. A relative target (`../sites-available/<name>`, as `ln -s` is often given) is read from
  `sites-enabled`; both paths are compared without their `.` and `..`, then as the files they
  lead to, so an nginx directory reached through another link passes too. A link to the config's
  own name passes even before its file exists. `nginxConfigExists()` does not change: its
  documentation says it checks that a link exists, not where it leads.
- **Every command follows the `sudo` option.** `NginxOptions::$sudo` was read by the four service
  commands only: `nginxConfigCreate()`, `nginxConfigDelete()`, `nginxTest()`, and the copy, put
  back and removals of `nginxConfigInstall()` asked for sudo whatever it said. They now follow it.
  It stays true by default, so nothing changes for a caller that does not set it; false fits a
  process already running as root, or nginx running as the current user (Homebrew). A `sudo` left
  null counts as true, where the service commands handed it on as it was.
- **An empty `dir` is refused.** Without it, `sites-available` and `sites-enabled` were relative
  paths, read from wherever the process stood, and the error that followed named a missing
  directory, not the missing option. The four methods that read them now throw a
  `DirectoryException`, `The nginx directory is not set: give the "dir" option, e.g.
  "/etc/nginx".`, before anything is asked for. There is no default: the directory differs
  between systems.
- **`signal` and `prefix` take a value.** They were typed `?bool`, while `nginx -s` takes a signal
  and `-p` a path, so neither could be used. They are `?string`, written `-s 'reload'` and
  `-p '/usr/local/nginx'`.
- **`nginxConfigCreate()` hands the shell its link between single quotes.** The vhost was enabled by
  `ln -s <file> <link>` with both paths pasted as they were: measured on a test machine, a `;` in
  the file name ended the line, and the rest of the name ran as root. Read by the shell, the line
  now holds the two paths and nothing more, as the lines of `makeFile()` and `deleteFile()` already
  did.
- **A config file name is a single file name.** `nginxConfigCreate()`, `nginxConfigDelete()` and
  `nginxConfigExists()` refuse a name that is empty, `.`, `..` or holds a `/`, with an
  `InvalidArgumentException` naming it, before anything is asked for. A `/` made a directory under
  `sites-available` and wrote the file in it; a `..` would have written, or deleted, as root outside
  `sites-available` and `sites-enabled`.
- **`redirectBlock()` can send visitors to `http`.** The scheme was written into the emitted line
  and could not be asked for, so every generated block redirected to `https` whether or not
  anything served it. On a site with no certificate the redirection pointed at an endpoint
  nothing was listening on — and where the application redirects back to its own canonical URL,
  the two closed a loop the visitor never got out of. The new `$scheme` parameter comes last and
  defaults to `UriScheme::HTTPS`, so no existing call changes what it emits. An unknown scheme
  raises `InvalidArgumentException`, as an unknown direction already did.
- **The `RedirectDirection` tests never ran.** Their file was named `RedirectDirection.php`, and
  PHPUnit only reads files ending in `Test.php`: twelve tests, written in the first release, had
  never been run. Renamed `RedirectDirectionTest.php`; they pass.

---

## [0.0.1] - 2025-08-12

### Added

- `NginxTrait`, built on `oihana/php-commands`, to drive nginx from PHP:
  - `nginxConfigCreate()`, `nginxConfigExists()` and `nginxConfigDelete()` write, check and remove
    a vhost in `sites-available` and its link in `sites-enabled` ;
  - `nginxTest()` runs `nginx -t` ;
  - `nginxReload()`, `nginxRestart()`, `nginxStart()` and `nginxStop()` drive the service, with
    `systemctl` on Linux and `brew services` on macOS ;
  - `initializeNginxOptions()` sets the options every call starts from.
- `NginxOptions` and `NginxOption`: the nginx command-line options (`-c`, `-e`, `-g`, `-p`, `-q`,
  `-s`, `-t`, `-T`, `-v`, `-V`, `-h`), plus the library's own (`dir`, `enabled`, `sudo`, …), with
  `getSiteAvailableDirectory()` and `getSiteEnabledDirectory()`.
- `redirectBlock()`: the `if ( $host = … ) { return 301 … }` blocks that send a domain to its
  subdomain (`OUTBOUND`) or a subdomain to its domain (`INBOUND`).
- Enums: `NginxPath` (`sites-available`, `sites-enabled`, `snippets`), `NginxSignal` (`quit`,
  `reload`, `stop`) and `RedirectDirection` (`inbound`, `outbound`).
