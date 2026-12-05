<?php

namespace oihana\nginx\traits;

use InvalidArgumentException;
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
     * @param string      $fileName The name of the config file.
     * @param string|null $content The content of the nginx config file.
     * @param array|NginxOptions|null $options Optional install options. Can be a flat array, a NginxOptions instance, or null to use internal defaults.
     * @param bool $verbose If true, outputs command execution feedback.
     * @param bool $silent If true, suppresses command output entirely.
     * @return int ExitCode::SUCCESS (0): a failure throws instead.
     *
     * @throws DirectoryException Throws if the nginx folder not exist.
     * @throws InvalidArgumentException When the name is not a single file name.
     * @throws RuntimeException When the file or the link cannot be written: the shell's code is the exception's.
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

        // A file that cannot be written throws here: no link is made to it.

        $this->makeFile
        (
            filePath : $fileSitesAvailable ,
            content  : $content ,
            verbose  : $verbose ,
            sudo     : true
        ) ;

        if( $verbose )
        {
            $this->info( sprintf( '[✓] The nginx config file "%s" is created.' , $fileSitesAvailable ) ) ;
        }

        $linked = is_link( $fileSitesEnabled ) ;

        if( !$linked )
        {
            $this->system
            (
                command : [ 'ln -s' , escapeshellarg( $fileSitesAvailable ) , escapeshellarg( $fileSitesEnabled ) ] ,
                silent  : $silent ,
                verbose : $verbose ,
                sudo    : true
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
     * @throws RuntimeException When the file or the link cannot be removed: the shell's code is the exception's.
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

        // A file that cannot be removed throws here: its link is left as it is.

        $this->deleteFile
        (
            filePath : $fileSitesAvailable ,
            verbose  : $verbose ,
            sudo     : true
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
                sudo     : true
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
     * Reload the nginx configuration, start the new worker process with a new configuration,
     * gracefully shut down old worker processes.
     * @param array|NginxOptions|null $options
     * @param bool $verbose
     * @param bool $silent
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
            sudo    : $options->sudo
        ) ;
    }

    /**
     * Restart the nginx configuration, start the new worker process with a new configuration,
     * gracefully shut down old worker processes.
     * @param array|NginxOptions|null $options
     * @param bool $verbose
     * @param bool $silent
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
            sudo    : $options->sudo
        ) ;
    }

    /**
     * Start the nginx configuration, start the new worker process with a new configuration.
     * @param array|NginxOptions|null $options
     * @param bool $verbose
     * @param bool $silent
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
            sudo    : $options->sudo
        ) ;
    }

    /**
     * Stops the nginx configuration, stops the worker process with a new configuration.
     * @param array|NginxOptions|null $options
     * @param bool $verbose
     * @param bool $silent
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
            sudo    : $options->sudo
        ) ;
    }

    /**
     * Executes the `nginx -t` command.
     *
     * Test the configuration file: nginx checks the configuration for correct syntax,
     * and then tries to open files referred in the configuration.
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
            sudo    : true     ,
        ) ;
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
