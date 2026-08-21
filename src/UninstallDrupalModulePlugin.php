<?php

namespace OBriat;

use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\DependencyResolver\Operation\OperationInterface;
use Composer\IO\IOInterface;
use Composer\Package\PackageInterface;
use Composer\Plugin\PluginInterface;
use Composer\Installer\PackageEvent;
use Composer\Installer\PackageEvents;
use Composer\Util\ProcessExecutor;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/**
 * A Composer plugin to display a message after creating a project.
 *
 * @internal
 */
class UninstallDrupalModulePlugin implements PluginInterface, EventSubscriberInterface
{
    /**
     * Composer object.
     *
     * @var \Composer\Composer
     */
    protected $composer;

    /**
     * @var ProcessExecutor $executor
     */
    protected $executor;
    /**
     * IO object.
     *
     * @var \Composer\IO\IOInterface
     */
    protected $io;

    /**
     * Configuration.
     *
     * @var \Drupal\Composer\Plugin\VendorHardening\Config
     */
    protected $config;

    /**
     * The Drush binary to run.
     *
     * @var string
     */
    protected $drush;

    /**
     * The Drush targets to run the commands on, keyed by display name.
     *
     * @var array
     */
    protected $sites;

    /**
     * The default and admin themes, keyed by Drush target.
     *
     * @var array
     */
    protected $systemThemes = [];

    /**
     * {@inheritdoc}
     */
    public function activate(Composer $composer, IOInterface $io)
    {
        $this->composer = $composer;
        $this->io = $io;
        $this->executor = new ProcessExecutor($this->io);
        $this->drush = $this->getDrushBinary();
        $this->sites = $this->getSites();
    }

    /**
     * {@inheritdoc}
     */
    public function deactivate(Composer $composer, IOInterface $io)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function uninstall(Composer $composer, IOInterface $io)
    {
    }

    /**
     * {@inheritdoc}
     */
    public static function getSubscribedEvents()
    {
        return [
        PackageEvents::PRE_PACKAGE_UNINSTALL => 'executeDrushPmu',
        ];
    }

    /**
     * Uninstall Drupal modules and themes.
     *
     * @param PackageEvent $event
     * @return void
     */
    public function executeDrushPmu(PackageEvent $event)
    {
        /** @var PackageInterface $package */
        $package = $event->getOperation()->getPackage();
        $type =  $package->getType();
        if ($type === "drupal-module") {
            $this->io->write('  - Uninstalling all Drupal modules in <info>' . $package->getName() . '</info>  package before removing its files:');
            $info_files = $this->getPackagesInfoFiles($package, $event);
            $jobs = $this->getJobs($info_files);
            foreach ($jobs as $key => list($info_file, $site, $target)) {
                $sep = ($key === array_key_last($jobs)) ? '└' : '├';
                $module_name = $info_file->getBasename('.info.yml');
                $this->executeCommand($this->drushCommand('pm:uninstall %s -y', $target), $module_name);
                $output = trim($this->executor->getErrorOutput());
                $label = 'drush pmu ' . $module_name . $this->siteLabel($site);
                if (substr($output, 0, 10) === '[success] ') {
                    $this->io->write('    ' . $sep . '─ ' . $label . ': <info>' . substr($output, 10) . '</info>');
                } else {
                    $this->io->writeError('    ' . $sep . '─ ' . $label . ': <comment>' . preg_replace('/^\n*.*:\n*\s*/im', '', $output) . '</comment>');
                }
            }
        } elseif ($type === "drupal-theme") {
            $this->io->write('  - Uninstalling all Drupal theme in <info>' . $package->getName() . '</info> before removing it:');
            $info_files = $this->getPackagesInfoFiles($package, $event);
            $jobs = $this->getJobs($info_files);
            foreach ($jobs as $key => list($info_file, $site, $target)) {
                $sep = ($key === array_key_last($jobs)) ? '└' : '├';
                $theme_name = $info_file->getBasename('.info.yml');
                $system_themes = $this->getSystemThemes($target);
                if ($theme_name === $system_themes['default']) {
                    $this->io->write('    ├─ ' . $theme_name . $this->siteLabel($site) . ' <comment>is the current default theme, revert it to stark!</comment>');
                    $this->executeCommand($this->drushCommand('config-set system.theme default stark -y', $target));
                }
                if ($theme_name === $system_themes['admin']) {
                    $this->io->write('    ├─ ' . $theme_name . $this->siteLabel($site) . ' <comment>is the current admin theme, revert it to stark!</comment>');
                    $this->executeCommand($this->drushCommand('config-set system.theme admin stark -y', $target));
                }

                $this->executeCommand($this->drushCommand('theme:uninstall %s -y', $target), $theme_name);
                $output = trim($this->executor->getErrorOutput());
                $label = 'drush thun ' . $theme_name . $this->siteLabel($site);
                if (substr($output, 0, 10) === '[success] ') {
                    $this->io->write('    ' . $sep . '─ ' . $label . ': <info>' . substr($output, 10) . '</info>');
                } else {
                    $this->io->writeError('    ' . $sep . '─ ' . $label . ': <comment>' . preg_replace('/^\n*.*:\n*\s*/im', '', $output) . '</comment>');
                }
            }
        }
    }

    /**
     * Return all package's info.yml files.
     * @param  PackageEvent $event
     * @param  PackageInterface $package
     * @return array
     */
    protected function getPackagesInfoFiles($package, $event)
    {
        $manager = $event->getComposer()->getInstallationManager();
        $install_path = $manager->getInstaller($package->getType())->getInstallPath($package);
        return iterator_to_array(
            Finder::create()
            ->files()
            ->name('*.info.yml')
            ->in($install_path)
            ->exclude('tests')
            ->sortByName()
            ->reverseSorting()
        );
    }

    /**
     * Return the Drush targets to run the commands on.
     *
     * The targets are read from the `extra.uninstall-drupal-modules.sites`
     * list of the root package, so that every site of a multisite install is
     * processed. Each entry is either:
     *   - a site URI or a multisite directory name ("jobs",
     *     "https://jobs.example.com"), turned into a `--uri=` option;
     *   - a site alias ("@self", "@jobs.dev"), used as the Drush target.
     * When the list is missing or empty, a single target-less run is done,
     * which is the historical behaviour of a single site install.
     *
     * @return array
     *   Display names mapped to Drush target arguments.
     */
    protected function getSites()
    {
        $extra = $this->composer->getPackage()->getExtra();
        $sites = isset($extra['uninstall-drupal-modules']['sites'])
            ? $extra['uninstall-drupal-modules']['sites']
            : [];

        if (!is_array($sites) || $sites === []) {
            return ['' => ''];
        }

        $targets = [];
        foreach ($sites as $site) {
            $site = (string) $site;
            if ($site === '') {
                continue;
            }
            $targets[$site] = ($site[0] === '@') ? $site : '--uri=' . $site;
        }

        return $targets ?: ['' => ''];
    }

    /**
     * Return the info file and site pairs to process.
     *
     * @param  array $info_files
     *   The package's info.yml files.
     * @return array
     *   A list of [info file, site display name, Drush target] triplets.
     */
    protected function getJobs(array $info_files)
    {
        $jobs = [];
        foreach ($info_files as $info_file) {
            foreach ($this->sites as $site => $target) {
                $jobs[] = [$info_file, $site, $target];
            }
        }

        return $jobs;
    }

    /**
     * Return the suffix identifying a site in the messages.
     *
     * @param  string $site
     *   The site display name.
     * @return string
     *   The suffix, empty on a single site install.
     */
    protected function siteLabel($site)
    {
        return ($site === '') ? '' : ' (' . $site . ')';
    }

    /**
     * Return the Drush binary to run.
     *
     * The project's own Drush is used when it is installed, as `drush` is not
     * always in the PATH (Docker based environments, CI images). It can be
     * overridden with the `extra.uninstall-drupal-modules.drush` setting of
     * the root package.
     *
     * @return string
     *   The Drush binary, ready to be inserted in a command line.
     */
    protected function getDrushBinary()
    {
        $extra = $this->composer->getPackage()->getExtra();
        if (!empty($extra['uninstall-drupal-modules']['drush'])) {
            return escapeshellarg($extra['uninstall-drupal-modules']['drush']);
        }

        $local = $this->composer->getConfig()->get('bin-dir') . '/drush';
        if (is_executable($local)) {
            return escapeshellarg($local);
        }

        return 'drush';
    }

    /**
     * Build a Drush command line for a given target.
     *
     * @param  string $command
     *   The Drush command, with its `sprintf()` placeholders if any.
     * @param  string $target
     *   The Drush target: a `--uri=` option, an alias, or an empty string.
     * @return string
     *   The command line, to be passed to executeCommand().
     */
    protected function drushCommand($command, $target = '')
    {
        $target = ($target === '') ? '' : ' ' . escapeshellarg($target);
        // The prefix is not a sprintf() format: protect its percent signs, as
        // the result is used as the format string by executeCommand().
        return str_replace('%', '%%', $this->drush . $target) . ' ' . $command;
    }

    /**
     * Return the default and admin theme.
     *
     * @param  string $target
     *   The Drush target the themes must be read from.
     * @return array
     */
    protected function getSystemThemes($target = '')
    {
        if (!isset($this->systemThemes[$target])) {
            $this->executor->execute($this->drushCommand('config-get --format=json system.theme', $target), $output);
            $json = json_decode($output, true);
            $this->systemThemes[$target] = [
                'default' => $json['default'] ?? '',
                'admin' => $json['admin'] ?? '',
            ];
        }

        return $this->systemThemes[$target];
    }


    /**
     * Executes a shell command with escaping.
     *
     * @param  string $cmd
     * @return bool
     */
    protected function executeCommand($cmd)
    {
        // Shell-escape all arguments except the command.
        $args = func_get_args();
        foreach ($args as $index => $arg) {
            if ($index !== 0) {
                $args[$index] = escapeshellarg($arg);
            }
        }

        // And replace the arguments.
        $command = call_user_func_array('sprintf', $args);
        $output = '';
        if ($this->io->isVerbose()) {
            $this->io->write('<comment>' . $command . '</comment>');
            $io = $this->io;
            $output = function ($type, $data) use ($io) {
                if ($type == Process::ERR) {
                    $io->write('<error>' . $data . '</error>');
                } else {
                    $io->write('<comment>' . $data . '</comment>');
                }
            };
        }
        return ($this->executor->execute($command, $output) == 0);
    }
}
