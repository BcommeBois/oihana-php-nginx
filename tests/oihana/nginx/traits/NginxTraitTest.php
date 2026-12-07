<?php

declare(strict_types=1);

namespace tests\oihana\nginx\traits ;

use oihana\commands\enums\BrewCommands;
use oihana\commands\enums\SystemCTLCommands;
use oihana\files\exceptions\DirectoryException;
use oihana\nginx\options\NginxOptions;
use oihana\nginx\traits\NginxTrait;

use InvalidArgumentException;
use RuntimeException;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Random\RandomException;
use function oihana\core\env\isMac;

/**
 * NginxTrait, through {@see RecordingNginx}: nothing is run, the commands are read.
 */
#[CoversTrait(NginxTrait::class)]
final class NginxTraitTest extends TestCase
{
    private RecordingNginx $nginx ;

    private string $root = '' ;

    /**
     * @throws RandomException
     */
    protected function setUp() :void
    {
        $this->root = sys_get_temp_dir() . '/oihana-nginx-trait-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->root . '/sites-available' , 0755 , true ) ;
        mkdir( $this->root . '/sites-enabled'   , 0755 , true ) ;

        $this->nginx = new RecordingNginx()->initializeNginxOptions( [ 'nginx' => [ 'dir' => $this->root ] ] ) ;
    }

    protected function tearDown() :void
    {
        exec( sprintf( 'rm -rf %s' , escapeshellarg( $this->root ) ) ) ;
    }

    // --------------------------------------------------------------------------- initializeNginxOptions

    public function testTheOptionsAreReadUnderTheNginxKey() :void
    {
        $nginx = new RecordingNginx()->initializeNginxOptions( [ 'nginx' => [ 'dir' => '/etc/nginx' , 'sudo' => false ] , 'other' => [] ] ) ;

        $this->assertInstanceOf( NginxOptions::class , $nginx->nginxOptions ) ;
        $this->assertSame( '/etc/nginx' , $nginx->nginxOptions->dir ) ;
        $this->assertFalse( $nginx->nginxOptions->sudo ) ;
    }

    public function testTheOptionsAreReadFlatToo() :void
    {
        $nginx = new RecordingNginx()->initializeNginxOptions( [ 'dir' => '/etc/nginx' ] ) ;

        $this->assertSame( '/etc/nginx' , $nginx->nginxOptions->dir ) ;
    }

    public function testWithoutOptionsTheDefaultsApply() :void
    {
        $nginx = new RecordingNginx()->initializeNginxOptions() ;

        $this->assertNull( $nginx->nginxOptions->dir ) ;
        $this->assertTrue( $nginx->nginxOptions->sudo ) ;
    }

    // --------------------------------------------------------------------------- nginxConfigCreate

    /**
     * @throws DirectoryException
     */
    public function testCreateWritesTheFileThenLinksIt() :void
    {
        $status = $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' ) ;

        $this->assertSame( 0 , $status ) ;
        $this->assertSame
        (
            [
                [ 'makeFile' , $this->available( 'example.com' ) , 'server {}' , true ] ,
                [ 'system' , [ 'ln -s' , escapeshellarg( $this->available( 'example.com' ) ) , escapeshellarg( $this->enabled( 'example.com' ) ) ] , null , true ] ,
            ] ,
            $this->nginx->calls
        ) ;
        $this->assertSame( [] , $this->nginx->messages , 'Not verbose: nothing to say.' ) ;
    }

    /**
     * A `;` in the name ended the line, and the rest ran as root: read by the shell, the line holds
     * the two paths and nothing more.
     *
     * @throws DirectoryException
     */
    public function testCreateHandsTheShellTwoPathsWhateverTheName() :void
    {
        $name = 'x;touch y $(id) `id`' ;

        $this->nginx->nginxConfigCreate( $name , 'server {}' ) ;

        $line   = implode( ' ' , $this->nginx->calls[ 1 ][ 1 ] ) ;
        $output = shell_exec( 'for a in ' . $line . ' ; do printf "%s\0" "$a" ; done' ) ;

        $this->assertSame
        (
            [ 'ln' , '-s' , $this->available( $name ) , $this->enabled( $name ) ] ,
            array_values( array_filter( explode( "\0" , (string) $output ) , fn( string $word ) => $word !== '' ) )
        ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testCreateLeavesALinkAlreadyThere() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' ) ;

        $this->assertSame( [ [ 'makeFile' , $this->available( 'example.com' ) , 'server {}' , true ] ] , $this->nginx->calls ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testCreateSaysWhatItDid() :void
    {
        $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , verbose : true ) ;

        $this->assertSame
        (
            [
                [ 'info' , sprintf( '[✓] The nginx config file "%s" is created.' , $this->available( 'example.com' ) ) ] ,
                [ 'info' , sprintf( '[✓] The nginx config symlink "%s" is created.' , $this->enabled( 'example.com' ) ) ] ,
            ] ,
            $this->nginx->messages
        ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testCreateMakesNoLinkToAFileItCouldNotWrite() :void
    {
        $this->nginx->codes = [ 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , verbose : true ) ) ;

        $this->assertSame( 1 , $thrown->getCode() ) ;
        $this->assertSame( [ [ 'makeFile' , $this->available( 'example.com' ) , 'server {}' , true ] ] , $this->nginx->calls , 'No link was asked for.' ) ;
        $this->assertSame( [] , $this->nginx->messages ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testCreatePassesALinkThatFailsOn() :void
    {
        $this->nginx->codes = [ 0 , 2 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , verbose : true ) ) ;

        $this->assertSame( 2 , $thrown->getCode() ) ;
        $this->assertSame
        (
            [ [ 'info' , sprintf( '[✓] The nginx config file "%s" is created.' , $this->available( 'example.com' ) ) ] ] ,
            $this->nginx->messages ,
            'Nothing is said of a link that was not made.'
        ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testCreateSaysALinkAlreadyThereIsInPlace() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , verbose : true ) ;

        $this->assertSame
        (
            [
                [ 'info' , sprintf( '[✓] The nginx config file "%s" is rewritten.' , $this->available( 'example.com' ) ) ] ,
                [ 'info' , sprintf( '[✓] The nginx config symlink "%s" is already in place.' , $this->enabled( 'example.com' ) ) ] ,
            ] ,
            $this->nginx->messages ,
            'Nothing was created: the file and the link were there.'
        ) ;
    }

    /**
     * A file already there is replaced, not created: the message said `is created` over a file
     * that had served for months.
     *
     * @throws DirectoryException
     */
    public function testCreateSaysAFileAlreadyThereIsRewritten() :void
    {
        touch( $this->available( 'example.com' ) ) ;

        $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , verbose : true ) ;

        $this->assertSame
        (
            [
                [ 'info' , sprintf( '[✓] The nginx config file "%s" is rewritten.' , $this->available( 'example.com' ) ) ] ,
                [ 'info' , sprintf( '[✓] The nginx config symlink "%s" is created.' , $this->enabled( 'example.com' ) ) ] ,
            ] ,
            $this->nginx->messages
        ) ;
    }

    /**
     * As `ln -s ../sites-available/<name>` leaves it: most links of a server are written so.
     *
     * @throws DirectoryException
     */
    public function testCreateTakesARelativeLinkToItsFileAsInPlace() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( '../sites-available/example.com' , $this->enabled( 'example.com' ) ) ;

        $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , verbose : true ) ;

        $this->assertSame( [ [ 'makeFile' , $this->available( 'example.com' ) , 'server {}' , true ] ] , $this->nginx->calls ) ;
        $this->assertSame
        (
            [ 'info' , sprintf( '[✓] The nginx config symlink "%s" is already in place.' , $this->enabled( 'example.com' ) ) ] ,
            $this->nginx->messages[ 1 ]
        ) ;
    }

    /**
     * The file is about to be written: a link to its name, even broken, is the one it needs.
     *
     * @throws DirectoryException
     */
    public function testCreateTakesABrokenRelativeLinkToItsNameAsInPlace() :void
    {
        symlink( '../sites-available/example.com' , $this->enabled( 'example.com' ) ) ;

        $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' ) ;

        $this->assertSame( [ [ 'makeFile' , $this->available( 'example.com' ) , 'server {}' , true ] ] , $this->nginx->calls ) ;
    }

    /**
     * The nginx directory reached through a link of its own: the paths differ, the file is the same.
     *
     * @throws DirectoryException
     */
    public function testCreateTakesALinkReachedThroughAnotherPathAsInPlace() :void
    {
        $alias = $this->root . '/alias' ;

        symlink( $this->root , $alias ) ;
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , [ 'dir' => $alias ] ) ;

        $this->assertSame( [ [ 'makeFile' , $alias . '/sites-available/example.com' , 'server {}' , true ] ] , $this->nginx->calls ) ;
    }

    /**
     * nginx would go on reading the other file, and the new one would be said in place.
     *
     * @throws DirectoryException
     */
    public function testCreateRefusesALinkToAnotherFile() :void
    {
        touch( $this->available( 'other.com' ) ) ;
        symlink( '../sites-available/other.com' , $this->enabled( 'example.com' ) ) ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , verbose : true ) ) ;

        $this->assertSame
        (
            sprintf
            (
                'The nginx config symlink "%s" leads to "../sites-available/other.com", not to "%s": nothing was changed.' ,
                $this->enabled( 'example.com' ) ,
                $this->available( 'example.com' )
            ) ,
            $thrown->getMessage()
        ) ;
        $this->assertSame( [] , $this->nginx->calls , 'Nothing is written.' ) ;
        $this->assertSame( [] , $this->nginx->messages ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testCreateSaysNothingOfALinkAlreadyThereWhenTheFileFails() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->codes = [ 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , verbose : true ) ) ;

        $this->assertSame( 1 , $thrown->getCode() ) ;
        $this->assertSame( [] , $this->nginx->messages ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testCreateUsesTheOptionsGiven() :void
    {
        $other = $this->root . '/other' ;

        mkdir( $other . '/sites-available' , 0755 , true ) ;
        mkdir( $other . '/sites-enabled'   , 0755 , true ) ;

        $this->nginx->nginxConfigCreate( 'example.com' , 'x' , [ 'dir' => $other ] ) ;

        $this->assertSame( $other . '/sites-available/example.com' , $this->nginx->calls[ 0 ][ 1 ] ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testCreateFollowsTheSudoOption() :void
    {
        $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' , [ 'sudo' => false ] ) ;

        $this->assertSame( [ 'write' , 'link' ] , $this->steps() ) ;
        $this->assertSame( [ false , false ] , $this->sudos() ) ;
    }

    public function testCreateRefusesAMissingSitesAvailable() :void
    {
        rmdir( $this->root . '/sites-available' ) ;

        $this->expectException( DirectoryException::class ) ;

        $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' ) ;
    }

    public function testCreateRefusesAMissingSitesEnabled() :void
    {
        rmdir( $this->root . '/sites-enabled' ) ;

        try
        {
            $this->nginx->nginxConfigCreate( 'example.com' , 'server {}' ) ;
        }
        catch ( DirectoryException )
        {
            $this->assertSame( [] , $this->nginx->calls , 'Nothing is written before both directories are known.' ) ;

            return ;
        }

        $this->fail( 'A missing sites-enabled directory was accepted.' ) ;
    }

    // --------------------------------------------------------------------------- nginxConfigExists

    /**
     * @throws DirectoryException
     */
    public function testExistsIsFalseWithoutTheFile() :void
    {
        $this->assertFalse( $this->nginx->nginxConfigExists( 'example.com' ) ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testExistsIsTrueWithTheFile() :void
    {
        touch( $this->available( 'example.com' ) ) ;

        $this->assertTrue( $this->nginx->nginxConfigExists( 'example.com' ) ) ;
        $this->assertFalse( $this->nginx->nginxConfigExists( 'example.com' , checkSymlink : true ) , 'The link was asked for, and is not there.' ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testExistsChecksTheLinkWhenAsked() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->assertTrue( $this->nginx->nginxConfigExists( 'example.com' , checkSymlink : true ) ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testALinkAloneIsNoConfiguration() :void
    {
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->assertFalse( $this->nginx->nginxConfigExists( 'example.com' , checkSymlink : true ) ) ;
    }

    // --------------------------------------------------------------------------- nginxConfigDelete

    /**
     * @throws DirectoryException
     */
    public function testDeleteRemovesTheFileThenTheLink() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $status = $this->nginx->nginxConfigDelete( 'example.com' ) ;

        $this->assertSame( 0 , $status ) ;
        $this->assertSame
        (
            [
                [ 'deleteFile' , $this->available( 'example.com' ) , true ] ,
                [ 'deleteFile' , $this->enabled( 'example.com' ) , true ] ,
            ] ,
            $this->nginx->calls
        ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testDeleteLeavesAMissingLinkAlone() :void
    {
        touch( $this->available( 'example.com' ) ) ;

        $this->nginx->nginxConfigDelete( 'example.com' ) ;

        $this->assertSame( [ [ 'deleteFile' , $this->available( 'example.com' ) , true ] ] , $this->nginx->calls ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testDeleteSaysWhatItDid() :void
    {
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->nginxConfigDelete( 'example.com' , verbose : true ) ;

        $this->assertSame
        (
            [
                [ 'info' , sprintf( '[✓] The nginx config file "%s" is removed.' , $this->available( 'example.com' ) ) ] ,
                [ 'info' , sprintf( '[✓] The nginx config symlink "%s" is removed.' , $this->enabled( 'example.com' ) ) ] ,
            ] ,
            $this->nginx->messages
        ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testDeleteLeavesTheLinkOfAFileItCouldNotRemove() :void
    {
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->codes = [ 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigDelete( 'example.com' , verbose : true ) ) ;

        $this->assertSame( 1 , $thrown->getCode() ) ;
        $this->assertSame( [ [ 'deleteFile' , $this->available( 'example.com' ) , true ] ] , $this->nginx->calls , 'The link was not asked to go.' ) ;
        $this->assertSame( [] , $this->nginx->messages ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testDeletePassesALinkThatFailsOn() :void
    {
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->codes = [ 0 , 3 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigDelete( 'example.com' , verbose : true ) ) ;

        $this->assertSame( 3 , $thrown->getCode() ) ;
        $this->assertSame
        (
            [ [ 'info' , sprintf( '[✓] The nginx config file "%s" is removed.' , $this->available( 'example.com' ) ) ] ] ,
            $this->nginx->messages ,
            'Nothing is said of a link that was not removed.'
        ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testDeleteSaysThereWasNoLinkToRemove() :void
    {
        touch( $this->available( 'example.com' ) ) ;

        $this->nginx->nginxConfigDelete( 'example.com' , verbose : true ) ;

        $this->assertSame
        (
            [
                [ 'info' , sprintf( '[✓] The nginx config file "%s" is removed.' , $this->available( 'example.com' ) ) ] ,
                [ 'info' , sprintf( '[✓] There is no nginx config symlink "%s" to remove.' , $this->enabled( 'example.com' ) ) ] ,
            ] ,
            $this->nginx->messages ,
            'Nothing was removed: there was no link.'
        ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testDeleteSaysNothingOfAMissingLinkWhenTheFileFails() :void
    {
        touch( $this->available( 'example.com' ) ) ;

        $this->nginx->codes = [ 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigDelete( 'example.com' , verbose : true ) ) ;

        $this->assertSame( 1 , $thrown->getCode() ) ;
        $this->assertSame( [] , $this->nginx->messages ) ;
    }

    /**
     * Removing it would turn the other file's site off.
     *
     * @throws DirectoryException
     */
    public function testDeleteRefusesALinkToAnotherFile() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        touch( $this->available( 'other.com' ) ) ;
        symlink( $this->available( 'other.com' ) , $this->enabled( 'example.com' ) ) ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigDelete( 'example.com' ) ) ;

        $this->assertStringContainsString( 'leads to "' . $this->available( 'other.com' ) . '"' , $thrown->getMessage() ) ;
        $this->assertSame( [] , $this->nginx->calls , 'Nothing is removed.' ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testDeleteFollowsTheSudoOption() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->nginxConfigDelete( 'example.com' , [ 'sudo' => false ] ) ;

        $this->assertCount( 2 , $this->nginx->calls ) ;
        $this->assertSame( [ false , false ] , $this->sudos() ) ;
    }

    public function testDeleteRefusesAMissingDirectory() :void
    {
        rmdir( $this->root . '/sites-enabled' ) ;

        $this->expectException( DirectoryException::class ) ;

        $this->nginx->nginxConfigDelete( 'example.com' ) ;
    }

    // --------------------------------------------------------------------------- nginxConfigInstall

    /**
     * @throws DirectoryException
     */
    public function testInstallWritesNothingWhenNginxAlreadyRefuses() :void
    {
        $this->nginx->codes = [ 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ) ;

        $this->assertStringContainsString( 'nginx already refuses its configuration, before anything is written for "example.com"' , $thrown->getMessage() ) ;
        $this->assertSame( [ 'test' ] , $this->steps() , 'Only nginx -t was asked for.' ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallAsksNginxBeforeAndAfterThenReloads() :void
    {
        $status = $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ;

        $this->assertSame( 0 , $status ) ;
        $this->assertSame( [ 'test' , 'write' , 'link' , 'test' , 'reload' ] , $this->steps() ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallReloadsOnlyWhenAsked() :void
    {
        $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' , reload : false ) ;

        $this->assertSame( [ 'test' , 'write' , 'link' , 'test' ] , $this->steps() ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallKeepsThePreviousFileThenRemovesTheCopy() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ;

        $this->assertSame( [ 'test' , 'keep' , 'write' , 'test' , 'reload' , 'remove copy' ] , $this->steps() ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallTakesARefusedNewFileBackOut() :void
    {
        $this->nginx->codes = [ 0 , 0 , 0 , 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ) ;

        $this->assertSame
        (
            'nginx refused the new config "example.com". It was taken back out: the new file is removed, and its link removed; '
            . 'nginx accepts its configuration again, and nothing was reloaded.' ,
            $thrown->getMessage()
        ) ;
        $this->assertSame( [ 'test' , 'write' , 'link' , 'test' , 'remove file' , 'remove link' , 'test' ] , $this->steps() ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallPutsBackTheFileOfAnEnabledSite() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->codes = [ 0 , 0 , 0 , 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ) ;

        $this->assertStringContainsString( 'It was taken back out: its previous file is back, its link left as it was;' , $thrown->getMessage() ) ;
        $this->assertSame( [ 'test' , 'keep' , 'write' , 'test' , 'put back' , 'test' , 'remove copy' ] , $this->steps() ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallPutsBackTheFileOfASiteNotEnabled() :void
    {
        touch( $this->available( 'example.com' ) ) ;

        $this->nginx->codes = [ 0 , 0 , 0 , 0 , 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ) ;

        $this->assertStringContainsString( 'It was taken back out: its previous file is back, and its link removed;' , $thrown->getMessage() ) ;
        $this->assertSame( [ 'test' , 'keep' , 'write' , 'link' , 'test' , 'put back' , 'remove link' , 'test' , 'remove copy' ] , $this->steps() ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallSaysWhenNginxStillRefusesAfterThat() :void
    {
        $this->nginx->codes = [ 0 , 0 , 0 , 1 , 0 , 0 , 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ) ;

        $this->assertStringContainsString( 'nginx STILL refuses its configuration after that' , $thrown->getMessage() ) ;
        $this->assertStringContainsString( 'do not restart nginx before `nginx -t` passes' , $thrown->getMessage() ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallPutsBackWhatWasThereWhenWritingFails() :void
    {
        touch( $this->available( 'example.com' ) ) ;

        $this->nginx->codes = [ 0 , 0 , 7 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ) ;

        $this->assertSame( 7 , $thrown->getCode() , 'The exception of the write goes on.' ) ;
        $this->assertSame( [ 'test' , 'keep' , 'write' , 'put back' , 'remove link' , 'remove copy' ] , $this->steps() ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallRemovesTheCopyWhenRefused() :void
    {
        touch( $this->available( 'example.com' ) ) ;
        symlink( $this->available( 'example.com' ) , $this->enabled( 'example.com' ) ) ;

        $this->nginx->codes = [ 0 , 0 , 0 , 1 ] ;

        $this->thrown( fn() => $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ) ;

        $kept = $this->nginx->calls[ 1 ][ 2 ] ;
        $last = end( $this->nginx->calls ) ;

        $this->assertSame( [ 'system' , 'rm' , '-f ' . explode( ' ' , $kept )[ 2 ] , true ] , $last , 'The copy made at the start is the one removed.' ) ;
    }

    public function testInstallRefusesANameBeforeAskingNginx() :void
    {
        try
        {
            $this->nginx->nginxConfigInstall( '../example.com' , 'server {}' ) ;
        }
        catch( InvalidArgumentException )
        {
            $this->assertSame( [] , $this->nginx->calls ) ;

            return ;
        }

        $this->fail( 'A name with a "/" was accepted.' ) ;
    }

    /**
     * `nginx -t` would test the other file, accept it, and nginx reload: all would look done.
     *
     * @throws DirectoryException
     */
    public function testInstallRefusesALinkToAnotherFileBeforeAskingNginx() :void
    {
        touch( $this->available( 'other.com' ) ) ;
        symlink( '../sites-available/other.com' , $this->enabled( 'example.com' ) ) ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ) ;

        $this->assertStringContainsString( 'leads to "../sites-available/other.com"' , $thrown->getMessage() ) ;
        $this->assertSame( [] , $this->nginx->calls , 'nginx is not even asked.' ) ;
    }

    /**
     * The copy, the put back and the removals too, not only the write.
     *
     * @throws DirectoryException
     */
    public function testInstallFollowsTheSudoOption() :void
    {
        touch( $this->available( 'example.com' ) ) ;

        $this->nginx->codes = [ 0 , 0 , 0 , 0 , 1 ] ;

        $this->thrown( fn() => $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' , [ 'sudo' => false ] ) ) ;

        $this->assertSame( [ 'test' , 'keep' , 'write' , 'link' , 'test' , 'put back' , 'remove link' , 'test' , 'remove copy' ] , $this->steps() ) ;
        $this->assertSame( array_fill( 0 , 9 , false ) , $this->sudos() ) ;
    }

    /**
     * @throws DirectoryException
     */
    public function testInstallRunsWithSudoByDefault() :void
    {
        touch( $this->available( 'example.com' ) ) ;

        $this->nginx->nginxConfigInstall( 'example.com' , 'server {}' ) ;

        $this->assertSame( array_fill( 0 , 7 , true ) , $this->sudos() ) ;
    }

    // --------------------------------------------------------------------------- the directory

    /**
     * @return array<string, array{string}>
     */
    public static function configMethodProvider() :array
    {
        return
        [
            'create'  => [ 'nginxConfigCreate'  ] ,
            'delete'  => [ 'nginxConfigDelete'  ] ,
            'exists'  => [ 'nginxConfigExists'  ] ,
            'install' => [ 'nginxConfigInstall' ] ,
        ] ;
    }

    /**
     * Without it the paths were relative, read from wherever the process stood.
     */
    #[DataProvider('configMethodProvider')]
    public function testAMissingDirectoryOptionIsRefused( string $method ) :void
    {
        $nginx = new RecordingNginx()->initializeNginxOptions() ;

        try
        {
            $nginx->$method( 'example.com' ) ;
        }
        catch( DirectoryException $exception )
        {
            $this->assertSame( 'The nginx directory is not set: give the "dir" option, e.g. "/etc/nginx".' , $exception->getMessage() ) ;
            $this->assertSame( [] , $nginx->calls , 'Nothing is asked for.' ) ;

            return ;
        }

        $this->fail( 'A config was handled without an nginx directory.' ) ;
    }

    #[DataProvider('configMethodProvider')]
    public function testAnEmptyDirectoryOptionIsRefused( string $method ) :void
    {
        $this->expectException( DirectoryException::class ) ;

        $this->nginx->$method( 'example.com' , options : [ 'dir' => '' ] ) ;
    }

    // --------------------------------------------------------------------------- the file name

    /**
     * @return array<string, array{string, string}>
     */
    public static function notOneFileNameProvider() :array
    {
        $cases = [] ;

        foreach( [ 'nginxConfigCreate' , 'nginxConfigDelete' , 'nginxConfigExists' ] as $method )
        {
            foreach( [ 'empty' => '' , 'dot' => '.' , 'dot dot' => '..' , 'a slash' => 'a/b' , 'a way out' => '../../etc/x' ] as $what => $name )
            {
                $cases[ $method . ', ' . $what ] = [ $method , $name ] ;
            }
        }

        return $cases ;
    }

    /**
     * A `/` made a directory under sites-available, and a `..` would leave it: the file was written,
     * or deleted, as root wherever the name led. Refused before anything is asked for.
     */
    #[DataProvider('notOneFileNameProvider')]
    public function testANameThatIsNotOneFileNameIsRefused( string $method , string $name ) :void
    {
        try
        {
            $this->nginx->$method( $name ) ;
        }
        catch( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( sprintf( '"%s" is not a single file name' , $name ) , $exception->getMessage() ) ;
        }

        $this->assertTrue( isset( $exception ) , $method . ' took "' . $name . '".' ) ;
        $this->assertSame( [] , $this->nginx->calls , 'Something was asked for.' ) ;
        $this->assertSame( [ '.' , '..' ] , scandir( $this->root . '/sites-available' ) ) ;
        $this->assertSame( [ '.' , '..' ] , scandir( $this->root . '/sites-enabled' ) ) ;
    }

    /**
     * A dot inside the name, as in every vhost of a domain, is one file name.
     *
     * @throws DirectoryException
     */
    public function testANameWithDotsIsOneFileName() :void
    {
        $this->assertFalse( $this->nginx->nginxConfigExists( 'shop.example.com..www' ) ) ;
    }

    // --------------------------------------------------------------------------- nginxTest

    public function testTestRunsNginxDashTWithSudo() :void
    {
        $status = $this->nginx->nginxTest() ;

        $this->assertSame( 0 , $status ) ;
        $this->assertSame( [ [ 'system' , 'nginx' , '-t' , true ] ] , $this->nginx->calls ) ;
        $this->assertSame( [] , $this->nginx->messages ) ;
    }

    public function testTestAddsTheOptionsGiven() :void
    {
        $this->nginx->nginxTest( [ 'config' => '/etc/nginx/nginx.conf' , 'quiet' => true ] ) ;

        $this->assertSame( [ [ 'system' , 'nginx' , "-c '/etc/nginx/nginx.conf' -q -t" , true ] ] , $this->nginx->calls ) ;
    }

    /**
     * As every command: false where the process is already root, or nginx runs as the user.
     */
    public function testTestFollowsTheSudoOption() :void
    {
        $this->nginx->nginxTest( [ 'sudo' => false ] ) ;

        $this->assertSame( [ [ 'system' , 'nginx' , '-t' , false ] ] , $this->nginx->calls ) ;
    }

    public function testTestSaysWhatItDoes() :void
    {
        $this->assertSame( 0 , $this->nginx->nginxTest( verbose : true ) ) ;
        $this->assertSame( [ [ 'info' , '[?] Test the Nginx configuration ' ] ] , $this->nginx->messages ) ;
    }

    /**
     * A refusal is an exception, never a code: a caller that wants to read it catches it.
     */
    public function testARefusalOfTestIsAnException() :void
    {
        $this->nginx->codes = [ 1 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->nginxTest( verbose : true ) ) ;

        $this->assertSame( 1 , $thrown->getCode() ) ;
        $this->assertSame( [ [ 'info' , '[?] Test the Nginx configuration ' ] ] , $this->nginx->messages ) ;
    }

    // --------------------------------------------------------------------------- the service

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function serviceProvider() :array
    {
        return
        [
            'reload'  => [ 'nginxReload'  , BrewCommands::BREW_SERVICES_RESTART , SystemCTLCommands::SYSTEM_CTL_RELOAD  ] ,
            'restart' => [ 'nginxRestart' , BrewCommands::BREW_SERVICES_RESTART , SystemCTLCommands::SYSTEM_CTL_RESTART ] ,
            'start'   => [ 'nginxStart'   , BrewCommands::BREW_SERVICES_START   , SystemCTLCommands::SYSTEM_CTL_START   ] ,
            'stop'    => [ 'nginxStop'    , BrewCommands::BREW_SERVICES_STOP    , SystemCTLCommands::SYSTEM_CTL_STOP    ] ,
        ] ;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function serviceMethodProvider() :array
    {
        return array_map( static fn( array $case ) :array => [ $case[ 0 ] ] , self::serviceProvider() ) ;
    }

    /**
     * brew on macOS, systemctl elsewhere. Only the branch of the machine running the tests is
     * exercised.
     */
    #[DataProvider('serviceProvider')]
    public function testTheServiceCommandOfThisSystem( string $method , string $brew , string $systemctl ) :void
    {
        $status = $this->nginx->$method() ;

        $this->assertSame( 0 , $status ) ;
        $this->assertSame( [ [ 'system' , [ isMac() ? $brew : $systemctl , 'nginx' ] , null , true ] ] , $this->nginx->calls ) ;
    }

    /**
     * As for `nginx -t`, a failure is an exception, never a code.
     */
    #[DataProvider('serviceMethodProvider')]
    public function testAServiceCommandThatFailsIsAnException( string $method ) :void
    {
        $this->nginx->codes = [ 5 ] ;

        $thrown = $this->thrown( fn() => $this->nginx->$method() ) ;

        $this->assertSame( 5 , $thrown->getCode() , 'The command\'s code travels with the exception.' ) ;
    }

    /**
     * Unlike `nginx -t`, the service commands follow the `sudo` option.
     */
    #[DataProvider('serviceMethodProvider')]
    public function testTheServiceCommandFollowsTheSudoOption( string $method ) :void
    {
        $this->nginx->$method( [ 'sudo' => false ] ) ;

        $this->assertFalse( $this->nginx->calls[ 0 ][ 3 ] ) ;
    }

    #[DataProvider('serviceMethodProvider')]
    public function testTheServiceCommandFollowsTheInitialOptions( string $method ) :void
    {
        $nginx = new RecordingNginx()->initializeNginxOptions( [ 'nginx' => [ 'sudo' => false ] ] ) ;

        $nginx->$method() ;

        $this->assertFalse( $nginx->calls[ 0 ][ 3 ] ) ;
    }

    // --------------------------------------------------------------------------- helpers

    private function available( string $name ) :string
    {
        return $this->root . '/sites-available/' . $name ;
    }

    private function enabled( string $name ) :string
    {
        return $this->root . '/sites-enabled/' . $name ;
    }

    /**
     * What the trait asked for, one word a step: `test`, `write`, `link`, `reload`, `keep` (the copy
     * of the previous file), `put back`, `remove file`, `remove link`, `remove copy`.
     *
     * @return list<string>
     */
    private function steps() :array
    {
        $available = escapeshellarg( $this->available( 'example.com' ) ) ;
        $enabled   = escapeshellarg( $this->enabled( 'example.com' ) ) ;

        return array_map( static function( array $call ) use ( $available , $enabled ) :string
        {
            [ $kind , $command ] = $call ;
            $args = $call[ 2 ] ?? null ;

            return match( true )
            {
                $kind === 'makeFile'                                     => 'write' ,
                $kind === 'system' && $command === 'nginx'               => 'test' ,
                $kind === 'system' && is_array( $command ) && $command[ 0 ] === 'ln -s' => 'link' ,
                $kind === 'system' && is_array( $command ) && $command[ 1 ] === 'nginx' => 'reload' ,
                $kind === 'system' && $command === 'cp' && str_starts_with( $args , '-p ' . $available . ' ' ) => 'keep' ,
                $kind === 'system' && $command === 'cp' && str_ends_with( $args , ' ' . $available ) => 'put back' ,
                $kind === 'system' && $command === 'rm' && $args === '-f ' . $available => 'remove file' ,
                $kind === 'system' && $command === 'rm' && $args === '-f ' . $enabled   => 'remove link' ,
                $kind === 'system' && $command === 'rm'                  => 'remove copy' ,
                default                                                  => 'other' ,
            } ;
        } , $this->nginx->calls ) ;
    }

    /**
     * Whether each call asked for sudo, in order.
     *
     * @return list<bool>
     */
    private function sudos() :array
    {
        return array_map( static fn( array $call ) :bool => $call[ 0 ] === 'deleteFile' ? $call[ 2 ] : $call[ 3 ] , $this->nginx->calls ) ;
    }

    /**
     * The exception the call throws; the test fails if it throws none.
     */
    private function thrown( callable $call ) :RuntimeException
    {
        try
        {
            $call() ;
        }
        catch( RuntimeException $exception )
        {
            return $exception ;
        }

        $this->fail( 'A failed command came back without an exception.' ) ;
    }
}
