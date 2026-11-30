<?php
/**
 * A PHP implementation of a Base16 Theme Builder
 * Chris Kempson (http://chriskempson.com)
 *
 * Follows the conventions at
 *     http://chriskempson.com/projects/base16/builder.md
 */

namespace Base16;

use Symfony\Component\Yaml\Yaml;
use Mexitek\PHPColors\Color;
use Cocur\Slugify\Slugify;

class Builder
{
	private $slugify;

	/**
	 * Parses a YAML file
	 */
	static public function parse($path)
	{
		return Yaml::parse( file_get_contents($path) );
	}

	/**
	 * Constructor
	 */
	public function __construct()
	{
		$this->slugify = new Slugify();
	}

	/**
	 * Uses git to fetch template or scheme sources
	 */
	public function fetchSources($url_list, $path)
	{
		foreach ($url_list as $name => $url) {
			if (!file_exists("$path/$name")) {
				exec("git clone $url $path/$name\n");
			}
		}
	}

	/**
	 * Uses git to update template or scheme sources
	 */
	public function updateSources($url_list, $path)
	{
		foreach ($url_list as $name => $url) {
			echo "\n-- $path/$name\n";

			if (file_exists("$path/$name")) {
				echo exec("git -C $path/$name pull\n") . "\n";
			}
			else {
				$this->fetchSources($url_list, $path);
			}
		}
	}

	/**
	 * Renders a template using Mustache
	 */
	public function renderTemplate($path, $file, $template_data)
	{
		$loader = new \Mustache_Loader_FilesystemLoader($path);
		$mustache = new \Mustache_Engine([
			'loader' => $loader,
			'partials_loader' => $loader
		]);
		$tpl = $mustache->loadTemplate($file);
		return $tpl->render($template_data);
	}

	/**
	 * Uses git to fetch template or scheme sources
	 */
	public function buildTemplateData($scheme_data, $vars)
	{
		$vars['scheme-name'] = $scheme_data["scheme"];
		$vars['scheme-author'] = $scheme_data["author"];
		$vars['scheme-url'] = $scheme_data["url"];
		$vars['scheme-slug'] = $this->slugify($scheme_data["scheme"]);

		if (str_contains($vars['scheme-slug'], '-light')) {
			$vars['scheme-variant'] = 'light';
			$vars['scheme-dark'] = '';
		}
		elseif (str_contains($vars['scheme-slug'], '-dark')) {
			$vars['scheme-variant'] = 'dark';
			$vars['scheme-dark'] = '-dark';
		}
		else {
			$color = new Color(str_replace('#', '', $scheme_data['base00']));
			if ($color->isDark()) {
				$vars['scheme-variant'] = 'dark';
				$vars['scheme-dark'] = '-dark';
			}
			else {
				$vars['scheme-variant'] = 'light';
				$vars['scheme-dark'] = '';
			}
		}

		$variants = [
			'default' => ['00', '01', '02', '03', '04', '05', '06', '07', '08',
				'09', '0A', '0B', '0C', '0D', '0E', '0F'],
			'dark' => ['10', '11', '12', '13', '14', '15', '16', '17', '18',
				'19', '1A', '1B', '1C', '1D', '1E', '1F'],
			'light' => ['20', '21', '22', '23', '24', '25', '26', '27', '28',
				'29', '2A', '2B', '2C', '2D', '2E', '2F']
		];

		foreach ($variants as $variant => $bases) {
			foreach ($bases as $base) {
				$base_key = 'base0' . substr($base, -1);
				$color = new Color(str_replace('#', '', $scheme_data[$base_key]));
				switch ($vars['scheme-variant'].'/'.$variant) {
					case 'light/light':
					case 'dark/dark':
						$color = new Color($color->lighten(10));
						break;
					case 'light/dark':
					case 'dark/light':
						$color = new Color($color->darken(10));
						break;
				}

				$vars[$base_key . '-hex'] = $color->getHex();
				$vars[$base_key . '-hex-bgr'] = substr($color->getHex(), 4, 2) .
					substr($color->getHex(), 2, 2) . substr($color->getHex(), 0, 2);
				$vars[$base_key . '-hex-r'] = substr($color->getHex(), 0, 2);
				$vars[$base_key . '-hex-g'] = substr($color->getHex(), 2, 2);
				$vars[$base_key . '-hex-b'] = substr($color->getHex(), 4, 2);
				$vars[$base_key . '-rgb-r'] = $color->getRgb()['R'];
				$vars[$base_key . '-rgb-g'] = $color->getRgb()['G'];
				$vars[$base_key . '-rgb-b'] = $color->getRgb()['B'];
				$vars[$base_key . '-dec-r'] = str_replace(".0000000000", "",
					number_format($color->getRgb()['R'] / 255, 10));
				$vars[$base_key . '-dec-g'] = str_replace(".0000000000", "",
					number_format($color->getRgb()['G'] / 255, 10));
				$vars[$base_key . '-dec-b'] = str_replace(".0000000000", "",
					number_format($color->getRgb()['B'] / 255, 10));
				$vars[$base_key . '-hsl-h'] = $color->getHsl()['H'];
				$vars[$base_key . '-hsl-s'] = $color->getHsl()['S'];
				$vars[$base_key . '-hsl-l'] = $color->getHsl()['L'];
			}
		}
		return $vars;
	}

	/**
	 * Converts an XML property list to a binary property list
	 */
	public function convertToBinary($plist)
	{
		$proc = proc_open('plutil -convert binary1 -o - -', [
			0 => ['pipe', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w']
		], $pipes);
		if (!is_resource($proc)) {
			throw new \RuntimeException("Cannot execute plutil");
		}
		fwrite($pipes[0], $plist->toXML());
		fclose($pipes[0]);
		$out = stream_get_contents($pipes[1]);
		$err = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		if (proc_close($proc)) {
			throw new \RuntimeException("plutil: $err");
		}
		return $out;
	}

	/**
	 * Writes a file
	 */
	public function writeFile($file_path, $file_name, $contents)
	{
		if (!is_dir($file_path)) mkdir($file_path);
		file_put_contents($file_path . '/' . $file_name, $contents);
	}

	/**
	 * Slugify a string
	 */
	public function slugify($string)
	{
		return $this->slugify->slugify($string);
	}

}
