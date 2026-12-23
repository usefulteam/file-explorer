import { config } from "./config";

/**
 * Translate `text` and fill in its placeholders (`%s`, `%d`, or `%1$s`, `%2$d`...).
 *
 * Every string passed here must be a literal that is also listed in `modules/Spa/UiStrings.php`,
 * where WordPress translates it (`UiStringsTest` checks that).
 */
export function __(text: string, ...args: (string | number)[]): string {
	const translated = config.strings[text] ?? text;
	if (args.length === 0) return translated;
	let next = 0;
	return translated.replace(/%(?:(\d+)\$)?[sd]/g, (_match, position?: string) =>
		String(args[position ? Number(position) - 1 : next++] ?? ""),
	);
}
