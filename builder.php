<?php
/**
 * Base16 Builder CLI (Command Line Interface)
 */

// Global functions
function printerr ($message, $code = 0) {
	fwrite(STDERR, $message . "\n");
	if ($code) {
		exit($code);
	}
}

// Source paths
$sources_list = 'sources.yaml';
$schemes_list = 'sources/schemes/list.yaml';
$templates_list = 'sources/templates/list.yaml';

if (!file_exists(__DIR__ . '/vendor/autoload.php')) {
	printerr("You must run 'composer install' before using base16-builder-php.", 1);
}

error_reporting(E_ALL ^ (E_NOTICE | E_WARNING | E_DEPRECATED));

use Base16\Builder;
use CFPropertyList\CFTypeDetector;
use CFPropertyList\CFPropertyList;
use CFPropertyList\CFData;
use Symfony\Component\Yaml\Yaml;
use Symfony\Component\Yaml\Exception\ParseException;
require __DIR__ . '/vendor/autoload.php';

$builder = new Builder;

// Parse sources lists
$src_list = Builder::parse($sources_list);
$sch_list = [];
$tpl_list = [];

if (file_exists($schemes_list)) {
	$sch_list = Builder::parse($schemes_list);
}

if (file_exists($templates_list)) {
	$tpl_list = Builder::parse($templates_list);
}

/**
 * Switches between functions based on supplied argument
 */
switch (@$argv[1]) {

	/**
	* Displays a help message
	*/
	case '-help':
	case '--help':
		echo <<<'END'
		Base16 Builder PHP CLI
		https://github.com/chriskempson/base16-builder-php (forked by vbwx)

		Usage: php builder.php -update
		       php builder.php [-p PLIST_FILE] [TEMPLATE ...]

		END;
		break;

	/**
	* Updates template and scheme sources
	*/
	case '-update':
	case '--update':
		$builder->updateSources($src_list, 'sources');

		// Parse source lists incase the sources have just been fetched
		if (file_exists($schemes_list)) {
			$sch_list = Builder::parse($schemes_list);
		}

		if (file_exists($templates_list)) {
			$tpl_list = Builder::parse($templates_list);
		}

		$builder->updateSources($sch_list, 'schemes');
		$builder->updateSources($tpl_list, 'templates');
		break;

	/**
	* Build all themes and schemes
	*/
	default:
		if (count($sch_list) == 0) {
			echo "Warning: Could not parse schemes or missing $schemes_list, did you run `php {$argv[0]} -update`?\n";
		}
		if (count($tpl_list) == 0) {
			echo "Warning: Could not parse templates or missing $templates_list, did you run `php {$argv[0]} -update`?\n";
		}

		$term_plist = null;
		$color_plist = null;
		$custom_plist = false;
		$detector = new CFTypeDetector();
		exec('plutil -help', $out, $no_plutil);
		unset($out);

		if (@$argv[1] === '-p') {
			if (empty($argv[2])) {
				printerr("PLIST file argument is missing", 1);
			}
			if ($no_plutil) {
				printerr("Option -p doesn't work without plutil!");
			}
			else {
				try {
					// PHP can't parse XML which contains escape characters
					$term_plist = new CFPropertyList();
					$term_plist->parse(str_replace("\033", "<<033>>", file_get_contents($argv[2])), CFPropertyList::FORMAT_XML);
					$custom_plist = true;
				}
				catch (\CFPropertyList\IOException $ex) {
					printerr("Cannot read PLIST file " . $argv[2], 66);
				}
				catch (Exception $ex) {
					printerr("Cannot parse PLIST file " . $argv[2], 66);
				}
				if (!$term_plist) {
					printerr("PLIST file " . $argv[2] . " is empty", 66);
				}
			}
			array_shift($argv); array_shift($argv);
		}
		array_shift($argv);

		// Loop templates repositories
		if ($argv) {
			$tpl_list = array_intersect_key($tpl_list, array_flip($argv));
		}
		foreach ($tpl_list as $tpl_name => $tpl_url) {
			echo "\n-- $tpl_name\n";
			$tpl_path = "templates/$tpl_name/templates/";
			$tpl_confs = Builder::parse($tpl_path . "config.yaml");

			// Loop template files
			foreach ($tpl_confs as $tpl_file => $tpl_conf) {
				if (@$tpl_conf['color-template'] && @$tpl_conf['plist-template']) {
					if ($no_plutil) {
						echo "Skipping $tpl_file.mustache because plutil is not installed\n";
						continue;
					}
					if (!$custom_plist) {
						try {
							$term_plist = new CFPropertyList($tpl_path . $tpl_conf['plist-template']);
						}
						catch (\CFPropertyList\IOException $ex) {
							printerr("Cannot read PLIST file " . $tpl_conf['plist-template'], 66);
						}
						catch (Exception $ex) {
							printerr("Cannot parse PLIST file " . $tpl_conf['plist-template'], 66);
						}
						if (!$term_plist) {
							printerr("PLIST file " . $tpl_conf['plist-template'] . " is empty", 66);
						}
					}
					try {
						$color_plist = new CFPropertyList($tpl_path . $tpl_conf['color-template']);
					}
					catch (\CFPropertyList\IOException $ex) {
						printerr("Cannot read PLIST file " . $tpl_conf['color-template'], 66);
					}
					catch (Exception $ex) {
						printerr("Cannot parse PLIST file " . $tpl_conf['color-template'], 66);
					}
					if (!$color_plist) {
						printerr("PLIST file " . $tpl_conf['color-template'] . " is empty", 66);
					}
				}

				$file_path = "templates/$tpl_name/" . $tpl_conf['output'];
				$prefix = (@$tpl_conf['no-prefix'] ? '' : (@$tpl_conf['prefix'] ? $tpl_conf['prefix'] : 'Base16'));
				if ($prefix) {
					if (@$tpl_conf['nice-filename']) {
						$prefix .= ' ';
					}
					else {
						$prefix = strtolower($prefix).'-';
					}
				}
				$tpl_conf['themes'] = [];

				// Remove all previous output
				array_map('unlink', glob("$file_path/" . $prefix . '*' . $tpl_conf['extension']));

				// Loop scheme repositories
				foreach ($sch_list as $sch_name => $sch_url) {
					// Loop scheme files
					foreach (glob("schemes/$sch_name/*.yaml") as $sch_file) {

						$sch_data = Builder::parse($sch_file);
						$sch_data['url'] = $sch_url;
						$tpl_data = $builder->buildTemplateData($sch_data, $tpl_conf);

						$file_name = $prefix . (@$tpl_conf['nice-filename'] ? $tpl_data['scheme-name'] :
							$tpl_data['scheme-slug']) . $tpl_conf['extension'];
						$tpl_data['output-path'] = $tpl_conf['output'] . '/' . $file_name;

						$render = $builder->renderTemplate($tpl_path, $tpl_file, $tpl_data);

						if ($term_plist && $color_plist) {
							try {
								$data = Yaml::parse($render);
							}
							catch (ParseException $ex) {
								printerr("Cannot parse YAML data generated from $tpl_path$tpl_file.mustache", 1);
							}
							try {
								foreach ($data as $key => $val) {
									if (($prop = $term_plist->get(0)->get($key))) {
										if (substr($key, -5) == 'Color') {
											$color_plist->get(0)->get('$objects')->get(1)->get('NSRGB')->setValue($val);
											// This is what should work:
											// $prop->setValue($color_plist->toBinary());
											// Here is what we have to do instead, otherwise the color is an invalid plist
											$prop->setValue($builder->convertToBinary($color_plist));
										}
										else {
											$prop->setValue($val);
										}
									}
									else {
										if (substr($key, -5) == 'Color') {
											$color_plist->get(0)->get('$objects')->get(1)->get('NSRGB')->setValue($val);
											// This is what should work:
											// $term_plist->get(0)->add($key, new CFData($color_plist->toBinary()));
											// Here is what we have to do instead, otherwise the color is an invalid plist
											$term_plist->get(0)->add($key, new CFData($builder->convertToBinary($color_plist)));
										}
										else {
											$term_plist->get(0)->add($key, $detector->toCFType($val));
										}
									}
								}
								// Replace octal codes with escape characters
								$render = str_replace("<<033>>", "\033", $term_plist->toXML());
							}
							catch (RuntimeException $ex) {
								printerr($ex->getMessage(), 1);
							}
							catch (Exception $ex) {
								printerr("PLIST file is not a valid Terminal profile", 66);
							}
						}
						$builder->writeFile($file_path, $file_name, $render);

						if (@$tpl_conf['package-file']) {
							$tpl_conf['themes'][] = $tpl_data;
						}

						echo "Built " . $tpl_conf['output'] . "/$file_name\n";
					}
				}
				if (@$tpl_conf['package-file']) {
					$tpl_conf['themes'][array_key_last($tpl_conf['themes'])]['last'] = true;
					$render = $builder->renderTemplate($tpl_path, "package", $tpl_conf);
					$builder->writeFile("templates/$tpl_name", $tpl_conf['package-file'], $render);
	
					echo "Built " . $tpl_conf['package-file'] . "\n";
				}
				if (!$custom_plist) {
					$term_plist = null;
				}
				$color_plist = null;
			}
		}
		break;
}
