<?php

namespace oihana\nginx\traits;

use InvalidArgumentException;
use Random\RandomException;
use RuntimeException;

use oihana\commands\enums\BrewCommands;
use oihana\commands\enums\ExitCode;
use oihana\commands\enums\SystemCTLCommands;
use oihana\commands\traits\CommandTrait;
use oihana\commands\traits\ConsoleLoggerTrait;
use oihana\commands\traits\FileTrait;

use oihana\files\exceptions\DirectoryException;
use oihana\files\exceptions\FileException;

use oihana\nginx\options\NginxOption;
use oihana\nginx\options\NginxOptions;

use function oihana\core\env\isMac;
use function oihana\files\assertDirectory;
use function oihana\files\path\canonicalizePath;
use function oihana\files\path\isAbsolutePath;
use function oihana\files\path\joinPaths;

/**
 * Provides functionality to supports the nginx command.
 */
trait NginxTrait
{
    use CommandTrait       ,
        ConsoleLoggerTrait ,
        FileTrait          ;

    /**
     * The 'nginx' constant.
     */
    public const string NGINX = 'nginx' ;

    protected const string DIR_SITES_AVAILABLE  = 'dirSitesAvailable'  ;
    protected const string DIR_SITES_ENABLED    = 'dirSitesEnabled'    ;
    protected const string FILE_SITES_AVAILABLE = 'fileSitesAvailable' ;
    protected const string FILE_SITES_ENABLED   = 'fileSitesEnabled'   ;
    protected const string NGINX_OPTIONS        = 'nginxOptions'       ;

    /**
     * Holds the default options for the nginx command.
     * @var NginxOptions|null
     */
    public ?NginxOptions $nginxOptions  = null ;

    /**
     * Initializes the default options of the nginx commands.
     *
     * The options are read under the `nginx` key when there is one, so a whole configuration can
     * be given as it is; otherwise the array itself is read as the options.
     *
     * Example input:
     * ```php
     * [
     *   'nginx' =>
     *   [
     *     'dir'  => '/etc/nginx' ,
     *     'sudo' => true ,
     *   ]
     * ]
     * ```
     *
     * @param array $init The options, under an `nginx` key or flat.
     * @return static Returns the current instance for method chaining.
     */
    public function initializeNginxOptions( array $init = [] ) :static
    {
        $this->nginxOptions = new NginxOptions( $init[ static::NGINX ] ?? $init ) ;
        return $this ;
    }

    /**
     * Creates a new Nginx config for a specific domain (and subdomain - optional).
     *
     * Writes the file and enables it, and nothing more: nginx is not asked whether it accepts it.
     * A refused file left enabled stops nginx at its next restart, and every site with it. To
     * write a config only if nginx accepts it, use {@see nginxConfigInstall()}.
     *
     * @param string      $fileName The name of the config file.
     * @param string|null $content The content of the nginx config file.
     * @param array|NginxOptions|null $options Optional install options. Can be a flat array, a NginxOptions instance, or null to use internal defaults.
     * @param bool $verbose If true, outputs command execution feedback.
     * @param bool $silent If true, suppresses command output entirely.
     * @return int ExitCode::SUCCESS (0): a failure throws instead.
     *
     * @throws DirectoryException Throws if the nginx folder not exist.
     * @throws InvalidArgumentException When the name is not a single file name.
     * @throws RuntimeException When the link in sites-enabled leads to another file, before anything is
     *                          written; or when the file or the link cannot be written: the shell's code
     *                          is the exception's.
     */
    public function nginxConfigCreate
    (
        string                  $fileName ,
        string|null             $content   = null ,
        array|NginxOptions|null $options   = null ,
        bool                    $verbose   = false ,
        bool                    $silent    = false ,
    ):int
    {
        $paths = $this->resolveNginxFilePaths( $fileName, $options ) ;

        $fileSitesAvailable = $paths[ static::FILE_SITES_AVAILABLE ] ;
        $fileSitesEnabled   = $paths[ static::FILE_SITES_ENABLED   ] ;
        $sudo               = $paths[ static::NGINX_OPTIONS ]->sudo ?? true ;

        $this->nginxConfigLinkCheck( $fileSitesAvailable , $fileSitesEnabled ) ;

        // Asked before the writing, so the message says whether a file was replaced.

        $existed = is_file( $fileSitesAvailable ) ;

        // A file that cannot be written throws here: no link is made to it.

        $this->makeFile
        (
            filePath : $fileSitesAvailable ,
            content  : $content ,
            verbose  : $verbose ,
            sudo     : $sudo
        ) ;

        if( $verbose )
        {
            $this->info( sprintf
            (
                $existed ? '[✓] The nginx config file "%s" is rewritten.' : '[✓] The nginx config file "%s" is created.' ,
                $fileSitesAvailable
            ) ) ;
        }

        $linked = is_link( $fileSitesEnabled ) ;

        if( !$linked )
        {
            $this->system
            (
                command : [ 'ln -s' , escapeshellarg( $fileSitesAvailable ) , escapeshellarg( $fileSitesEnabled ) ] ,
                silent  : $silent ,
                verbose : $verbose ,
                sudo    : $sudo
            ) ;
        }

        if( $verbose )
        {
            $this->info( sprintf
            (
                $linked ? '[✓] The nginx config symlink "%s" is already in place.' : '[✓] The nginx config symlink "%s" is created.' ,
                $fileSitesEnabled
            ) ) ;
        }

        return ExitCode::SUCCESS ;
    }

    /**
     * Delete an Nginx config for a specific domain (and subdomain - optional).
     * @param string $fileName The name of the config file.
     * @param array|NginxOptions|null $options Optional install options. Can be a flat array, a NginxOptions instance, or null to use internal defaults.
     * @param bool $verbose If true, outputs command execution feedback.
     * @return int ExitCode::SUCCESS (0): a failure throws instead.
     *
     * @throws DirectoryException Throws if the nginx folder not exist.
     * @throws FileException
     * @throws InvalidArgumentException When the name is not a single file name.
     * @throws RuntimeException When the link in sites-enabled leads to another file, before anything is
     *                          removed; or when the file or the link cannot be removed: the shell's code
     *                          is the exception's.
     */
    public function nginxConfigDelete
    (
        string                  $fileName ,
        array|NginxOptions|null $options   = null ,
        bool                    $verbose   = false
    ):int
    {
        $paths = $this->resolveNginxFilePaths( $fileName, $options ) ;

        $fileSitesAvailable = $paths[ static::FILE_SITES_AVAILABLE ] ;
        $fileSitesEnabled   = $paths[ static::FILE_SITES_ENABLED   ] ;
        $sudo               = $paths[ static::NGINX_OPTIONS ]->sudo ?? true ;

        $this->nginxConfigLinkCheck( $fileSitesAvailable , $fileSitesEnabled ) ;

        // A file that cannot be removed throws here: its link is left as it is.

        $this->deleteFile
        (
            filePath : $fileSitesAvailable ,
            verbose  : $verbose ,
            sudo     : $sudo
        ) ;

        if( $verbose )
        {
            $this->info( sprintf( '[✓] The nginx config file "%s" is removed.' , $fileSitesAvailable ) ) ;
        }

        $linked = is_link( $fileSitesEnabled ) ;

        if( $linked )
        {
            $this->deleteFile
            (
                filePath : $fileSitesEnabled ,
                verbose  : $verbose ,
                sudo     : $sudo
            ) ;
        }

        if( $verbose )
        {
            $this->info( sprintf
            (
                $linked ? '[✓] The nginx config symlink "%s" is removed.' : '[✓] There is no nginx config symlink "%s" to remove.' ,
                $fileSitesEnabled
            ) ) ;
        }

        return ExitCode::SUCCESS ;
    }

    /**
     * Checks if the Nginx configuration file exists (and optionally its symlink).
     *
     * With `$checkSymlink`, it says that a link of that name exists in sites-enabled, not where it
     * leads: {@see nginxConfigCreate()}, {@see nginxConfigDelete()} and {@see nginxConfigInstall()}
     * refuse one that leads to another file.
     *
     * @param string                  $fileName The name of the nginx config file (ex: example.com.www).
     * @param array|NginxOptions|null $options  Optional Nginx options to resolve paths.
     * @param bool $checkSymlink      Whether to also check if the symlink in sites-enabled exists.
     *
     * @return bool True if the file (and optionally the symlink) exists.
     *
     * @throws DirectoryException
     * @throws InvalidArgumentException When the name is not a single file name.
     */
    public function nginxConfigExists( string $fileName, array|NginxOptions|null $options = null, bool $checkSymlink = false): bool
    {
        $paths = $this->resolveNginxFilePaths( $fileName , $options ) ;

        $fileSitesAvailable = $paths[ static::FILE_SITES_AVAILABLE ] ;
        $fileSitesEnabled   = $paths[ static::FILE_SITES_ENABLED   ] ;

        if ( !is_file( $fileSitesAvailable ) )
        {
            return false;
        }

        if ( $checkSymlink && !is_link($fileSitesEnabled ) )
        {
            return false;
        }

        return true;
    }

    /**
     * Writes and enables a config, and keeps it only if nginx accepts it.
     *
     * {@see nginxConfigCreate()} enables a file without asking nginx: a refused file stays
     * enabled, nginx goes on serving its previous configuration so nothing shows, and its next
     * restart fails, taking every site with it. This method asks first, in four steps:
     *
     * 1. **Ask nginx first.** If it already refuses its configuration, the fault is in another
     *    file: nothing is written, and the exception says so.
     * 2. **Keep what was there**: the previous file, copied to the temporary directory, and whether
     *    it was enabled.
     * 3. **Write and enable, then ask nginx again.**
     * 4. **Accepted**: reload nginx, unless `$reload` is false. **Refused**: put back what was
     *    there — the previous file, or no file; no link if there was none — ask nginx once more to
     *    be sure it accepts again, and throw saying what was put back.
     *
     * If writing itself fails, what was there is put back too, and the exception goes on. The
     * temporary copy is removed in every case.
     *
     * @param string $fileName The name of the config file.
     * @param string|null $content The content of the nginx config file.
     * @param array|NginxOptions|null $options Optional options. Can be a flat array, a NginxOptions instance, or null to use internal defaults.
     * @param bool $reload Whether to reload nginx once it accepts the file.
     * @param bool $verbose If true, outputs command execution feedback.
     * @param bool $silent If true, suppresses command output entirely.
     *
     * @return int ExitCode::SUCCESS (0): a refusal throws instead.
     *
     * @throws DirectoryException When the nginx folders do not exist.
     * @throws RandomException
     */
    public function nginxConfigInstall
    (
        string                  $fileName ,
        string|null             $content  = null ,
        array|NginxOptions|null $options  = null ,
        bool                    $reload   = true ,
        bool                    $verbose  = false ,
        bool                    $silent   = false ,
    ):int
    {
        $paths = $this->resolveNginxFilePaths( $fileName , $options ) ;

        $fileSitesAvailable = $paths[ static::FILE_SITES_AVAILABLE ] ;
        $fileSitesEnabled   = $paths[ static::FILE_SITES_ENABLED   ] ;
        $sudo               = $paths[ static::NGINX_OPTIONS ]->sudo ?? true ;

        $this->nginxConfigLinkCheck( $fileSitesAvailable , $fileSitesEnabled ) ;

        if( !$this->nginxAccepts( $options , $verbose , $silent ) )
        {
            throw new RuntimeException( sprintf
            (
                'nginx already refuses its configuration, before anything is written for "%s": the '
                . 'fault is in another file, and nothing was changed. Run `nginx -t` to see which.' ,
                $fileName
            ) ) ;
        }

        $wasEnabled = is_link( $fileSitesEnabled ) ;
        $kept       = null ;

        if( is_file( $fileSitesAvailable ) )
        {
            $kept = joinPaths( sys_get_temp_dir() , 'oihana-nginx-' . $fileName . '-' . bin2hex( random_bytes( 4 ) ) ) ;

            $this->system
            (
                command : 'cp' ,
                args    : sprintf( '-p %s %s' , escapeshellarg( $fileSitesAvailable ) , escapeshellarg( $kept ) ) ,
                silent  : true ,
                verbose : $verbose ,
                sudo    : $sudo
            ) ;
        }

        try
        {
            try
            {
                $this->nginxConfigCreate( $fileName , $content , $options , $verbose , $silent ) ;
            }
            catch( RuntimeException $exception )
            {
                $this->nginxConfigPutBack( $fileSitesAvailable , $fileSitesEnabled , $kept , $wasEnabled , $verbose , $sudo ) ;

                throw $exception ;
            }

            if( $this->nginxAccepts( $options , $verbose , $silent ) )
            {
                if( $reload )
                {
                    $this->nginxReload( $options , $verbose , $silent ) ;
                }

                return ExitCode::SUCCESS ;
            }

            $restored = $this->nginxConfigPutBack( $fileSitesAvailable , $fileSitesEnabled , $kept , $wasEnabled , $verbose , $sudo ) ;

            // Asked once more: "put back" is a claim until nginx agrees with it.

            $after = $this->nginxAccepts( $options , $verbose , $silent )
                   ? 'nginx accepts its configuration again, and nothing was reloaded'
                   : 'nginx STILL refuses its configuration after that, so something else changed '
                     . 'meanwhile: do not restart nginx before `nginx -t` passes' ;

            throw new RuntimeException( sprintf
            (
                'nginx refused the new config "%s". It was taken back out: %s; %s.' ,
                $fileName ,
                $restored ,
                $after
            ) ) ;
        }
        finally
        {
            if( $kept !== null )
            {
                $this->system( command : 'rm' , args : '-f ' . escapeshellarg( $kept ) , silent : true , verbose : $verbose , sudo : $sudo ) ;
            }
        }
    }

    /**
     * Reloads nginx: `systemctl reload nginx`, so nginx reads its configuration again, starts new
     * workers with it and lets the old ones finish their requests.
     *
     * On macOS it is `brew services restart nginx`, a restart: `brew services` has no reload.
     *
     * Runs with sudo unless the `sudo` option is false.
     *
     * @param array|NginxOptions|null $options Optional options. Can be a flat array, a NginxOptions instance, or null to use internal defaults.
     * @param bool                    $verbose If true, outputs command execution feedback.
     * @param bool                    $silent  If true, suppresses command output entirely.
     * @return int ExitCode::SUCCESS (0): a failure throws instead.
     *
     * @throws RuntimeException When a command fails: the shell's code is the exception's.
     */
    public function nginxReload
    (
        array|NginxOptions|null $options = null ,
        bool                    $verbose = false ,
        bool                    $silent  = false ,
    )
    :int
    {
        $options = NginxOptions::resolve( $this->nginxOptions , $options ) ;
        return $this->system
        (
            command :
            [
                isMac() ? BrewCommands::BREW_SERVICES_RESTART : SystemCTLCommands::SYSTEM_CTL_RELOAD ,
                static::NGINX
            ],
            silent  : $silent ,
            verbose : $verbose ,
            sudo    : $options->sudo ?? true
        ) ;
    }

    /**
     * Restarts the nginx service: `systemctl restart nginx`, or `brew services restart nginx` on
     * macOS. nginx stops, then starts again: a configuration it refuses leaves it stopped.
     *
     * Runs with sudo unless the `sudo` option is false.
     *
     * @param array|NginxOptions|null $options Optional options. Can be a flat array, a NginxOptions instance, or null to use internal defaults.
     * @param bool                    $verbose If true, outputs command execution feedback.
     * @param bool                    $silent  If true, suppresses command output entirely.
     * @return int ExitCode::SUCCESS (0): a failure throws instead.
     *
     * @throws RuntimeException When a command fails: the shell's code is the exception's.
     */
    public function nginxRestart
    (
        array|NginxOptions|null $options = null ,
        bool                    $verbose = false ,
        bool                    $silent  = false ,
    )
    :int
    {
        $options = NginxOptions::resolve( $this->nginxOptions , $options ) ;
        return $this->system
        (
            command :
            [
                isMac() ? BrewCommands::BREW_SERVICES_RESTART : SystemCTLCommands::SYSTEM_CTL_RESTART ,
                static::NGINX
            ] ,
            silent  : $silent ,
            verbose : $verbose ,
            sudo    : $options->sudo ?? true
        ) ;
    }

    /**
     * Starts the nginx service: `systemctl start nginx`, or `brew services start nginx` on macOS.
     *
     * Runs with sudo unless the `sudo` option is false.
     *
     * @param array|NginxOptions|null $options Optional options. Can be a flat array, a NginxOptions instance, or null to use internal defaults.
     * @param bool                    $verbose If true, outputs command execution feedback.
     * @param bool                    $silent  If true, suppresses command output entirely.
     * @return int ExitCode::SUCCESS (0): a failure throws instead.
     *
     * @throws RuntimeException When a command fails: the shell's code is the exception's.
     */
    public function nginxStart
    (
        array|NginxOptions|null $options = null ,
        bool                    $verbose = false ,
        bool                    $silent  = false ,
    )
    :int
    {
        $options = NginxOptions::resolve( $this->nginxOptions , $options ) ;
        return $this->system
        (
            command :
            [
                isMac() ? BrewCommands::BREW_SERVICES_START : SystemCTLCommands::SYSTEM_CTL_START ,
                static::NGINX
            ],
            silent  : $silent ,
            verbose : $verbose ,
            sudo    : $options->sudo ?? true
        ) ;
    }

    /**
     * Stops the nginx service: `systemctl stop nginx`, or `brew services stop nginx` on macOS.
     *
     * Runs with sudo unless the `sudo` option is false.
     *
     * @param array|NginxOptions|null $options Optional options. Can be a flat array, a NginxOptions instance, or null to use internal defaults.
     * @param bool                    $verbose If true, outputs command execution feedback.
     * @param bool                    $silent  If true, suppresses command output entirely.
     * @return int ExitCode::SUCCESS (0): a failure throws instead.
     *
     * @throws RuntimeException When a command fails: the shell's code is the exception's.
     */
    public function nginxStop
    (
        array|NginxOptions|null $options = null ,
        bool                    $verbose = false ,
        bool                    $silent  = false ,
    )
    :int
    {
        $options = NginxOptions::resolve( $this->nginxOptions , $options ) ;
        return $this->system
        (
            command :
            [
                isMac() ? BrewCommands::BREW_SERVICES_STOP : SystemCTLCommands::SYSTEM_CTL_STOP ,
                static::NGINX
            ] ,
            silent  : $silent ,
            verbose : $verbose ,
            sudo    : $options->sudo ?? true
        ) ;
    }

    /**
     * Executes the `nginx -t` command.
     *
     * Test the configuration file: nginx checks the configuration for correct syntax,
     * and then tries to open files referred in the configuration. It runs with sudo unless the
     * `sudo` option is false: nginx reads its certificates and its logs, which root often owns.
     *
     * @param array|NginxOptions|null $options Optional install options. Can be a flat array, a NginxOptions instance, or null to use internal defaults.
     * @param bool                    $verbose If true, outputs command execution feedback.
     * @param bool                    $silent  If true, suppresses command output entirely.
     *
     * @return int ExitCode::SUCCESS (0) when nginx accepts its configuration.
     *
     * @throws RuntimeException When nginx refuses its configuration: the exception's code is
     *                          `nginx -t`'s. Catch it to read a refusal as an answer.
     */
    public function nginxTest
    (
        array|NginxOptions|null $options = null ,
        bool                    $verbose = false ,
        bool                    $silent  = false ,
    )
    :int
    {
        $options = NginxOptions::resolve( $this->nginxOptions , [ NginxOption::TEST => true ] , $options ) ;

        if( $verbose )
        {
            $this->info( '[?] Test the Nginx configuration ' ) ;
        }

        return $this->system
        (
            command : static::NGINX ,
            args    : (string) $options ,
            silent  : $silent  ,
            verbose : $verbose ,
            sudo    : $options->sudo ?? true ,
        ) ;
    }

    /**
     * Whether `nginx -t` passes: a yes or a no, never an exception.
     *
     * {@see nginxTest()} throws on a refusal, the one answer {@see nginxConfigInstall()} reads
     * rather than stops on.
     */
    protected function nginxAccepts( array|NginxOptions|null $options = null , bool $verbose = false , bool $silent = false ) :bool
    {
        try
        {
            $this->nginxTest( $options , $verbose , $silent ) ;

            return true ;
        }
        catch( RuntimeException )
        {
            return false ;
        }
    }

    /**
     * Refuses a link in sites-enabled that leads to another file than the config's own.
     *
     * A link of the config's name only says that it exists. One that leads to another file leaves
     * nginx reading that file: the config is written, said in place, even accepted by `nginx -t`,
     * and never read; and removing the link turns the other file's site off. It is said, not
     * replaced: someone put it there.
     *
     * The target may be relative, as `ln -s ../sites-available/<name>` leaves it, or absolute. A
     * relative one is read from sites-enabled; both paths are compared without their `.` and
     * `..`, then, if they still differ, as the files they lead to. A link to the config's own path
     * is in place even when that file does not exist yet.
     *
     * @throws RuntimeException When the link leads to another file.
     */
    protected function nginxConfigLinkCheck( string $fileSitesAvailable , string $fileSitesEnabled ) :void
    {
        if( !is_link( $fileSitesEnabled ) )
        {
            return ;
        }

        $target = (string) readlink( $fileSitesEnabled ) ;
        $path   = isAbsolutePath( $target ) ? $target : joinPaths( dirname( $fileSitesEnabled ) , $target ) ;

        if( canonicalizePath( $path ) === canonicalizePath( $fileSitesAvailable ) )
        {
            return ;
        }

        $real = realpath( $fileSitesEnabled ) ;

        if( $real !== false && $real === realpath( $fileSitesAvailable ) )
        {
            return ;
        }

        throw new RuntimeException( sprintf
        (
            'The nginx config symlink "%s" leads to "%s", not to "%s": nothing was changed.' ,
            $fileSitesEnabled ,
            $target ,
            $fileSitesAvailable
        ) ) ;
    }

    /**
     * Puts back what was there before {@see nginxConfigInstall()} wrote: the previous file, or no
     * file; no link if there was none. With sudo, unless `$sudo` is false.
     *
     * @return string What was put back, for the message of the refusal.
     */
    protected function nginxConfigPutBack( string $fileSitesAvailable , string $fileSitesEnabled , ?string $kept , bool $wasEnabled , bool $verbose = false , bool $sudo = true ) :string
    {
        if( $kept !== null )
        {
            $this->system( command : 'cp' , args : sprintf( '-p %s %s' , escapeshellarg( $kept ) , escapeshellarg( $fileSitesAvailable ) ) , silent : true , verbose : $verbose , sudo : $sudo ) ;
        }
        else
        {
            $this->system( command : 'rm' , args : '-f ' . escapeshellarg( $fileSitesAvailable ) , silent : true , verbose : $verbose , sudo : $sudo ) ;
        }

        if( !$wasEnabled )
        {
            $this->system( command : 'rm' , args : '-f ' . escapeshellarg( $fileSitesEnabled ) , silent : true , verbose : $verbose , sudo : $sudo ) ;
        }

        return ( $kept !== null ? 'its previous file is back' : 'the new file is removed' )
             . ( $wasEnabled ? ', its link left as it was' : ', and its link removed' ) ;
    }

    /**
     * Helper to resolve the Nginx file paths (sites-available and sites-enabled) with a specific config file name.
     *
     * @param string                  $fileName The name of the config file.
     * @param array|NginxOptions|null $options  The options definition to initialize the file paths.
     *
     * @return array{
     *    dirSitesAvailable  :string ,
     *    dirSitesEnabled   :string ,
     *    fileSitesAvailable :string ,
     *    fileSitesEnabled  :string ,
     *    nginxOptions      :NginxOptions
     * }
     *
     * @throws DirectoryException
     * @throws InvalidArgumentException When the name is not a single file name.
     */
    protected function resolveNginxFilePaths( string $fileName, array|NginxOptions|null $options = null ): array
    {
        // A single file name, or the file is written, or deleted, as root wherever the name leads:
        // a `/` makes a directory under sites-available, a `..` leaves it.

        if( $fileName === '' || $fileName === '.' || $fileName === '..' || str_contains( $fileName , '/' ) )
        {
            throw new InvalidArgumentException( sprintf
            (
                'The nginx config file name "%s" is not a single file name: it may not be empty, "." or "..", nor hold a "/".' ,
                $fileName
            ) ) ;
        }

        $nginxOptions = NginxOptions::resolve( $this->nginxOptions, options: $options ) ;

        // Without a directory the paths are relative, read from wherever the process stands.

        if( ( $nginxOptions->dir ?? '' ) === '' )
        {
            throw new DirectoryException( 'The nginx directory is not set: give the "dir" option, e.g. "/etc/nginx".' ) ;
        }

        $dirSitesAvailable = $nginxOptions->getSiteAvailableDirectory();

        assertDirectory( $dirSitesAvailable );

        $dirSitesEnabled = $nginxOptions->getSiteEnabledDirectory();

        assertDirectory( $dirSitesEnabled ) ;

        $fileSitesAvailable = joinPaths( $dirSitesAvailable , $fileName ) ;
        $fileSitesEnabled   = joinPaths( $dirSitesEnabled   , $fileName ) ;

        return
        [
            static::DIR_SITES_AVAILABLE  => $dirSitesAvailable  ,
            static::DIR_SITES_ENABLED    => $dirSitesEnabled    ,
            static::FILE_SITES_AVAILABLE => $fileSitesAvailable ,
            static::FILE_SITES_ENABLED   => $fileSitesEnabled   ,
            static::NGINX_OPTIONS        => $nginxOptions       ,
        ];
    }
}
