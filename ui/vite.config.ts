import solid from "@solidjs/vite-plugin";
import tailwindcss from "@tailwindcss/vite";
import { existsSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { defineConfig, type Plugin } from "vite";

/** Strip `data-component="…"` debugging markers from production builds. */
const stripDataComponent = (): Plugin => ({
	name: "strip-data-component",
	apply: (_config, { mode }) => mode === "production",
	enforce: "pre",
	transform(code, id) {
		if (!/[\\/]src[\\/].*\.tsx$/.test(id) || !code.includes("data-component"))
			return;
		return {
			code: code.replace(/\s+data-component="[^"]*"/g, ""),
			map: null,
		};
	},
});

/**
 * Rewrite `import { Icon } from "@lucide/solid"` into per-icon imports (`@lucide/solid/icons/<name>`).
 * The @lucide/solid barrel holds ~1,900 JSX files, and every one of them would be transformed.
 */
const LUCIDE_ICONS_DIR = fileURLToPath(
	new URL("./node_modules/@lucide/solid/dist/source/icons/", import.meta.url),
);
const lucideIconFile = (name: string) =>
	name
		.replace(/([a-z0-9])([A-Z])/g, "$1-$2")
		.replace(/([a-zA-Z])(\d)/g, "$1-$2")
		.toLowerCase();
const lucidePerIconImports = (): Plugin => ({
	name: "lucide-per-icon-imports",
	enforce: "pre",
	transform(code, id) {
		if (!/[\\/]src[\\/].*\.tsx?$/.test(id) || !code.includes("@lucide/solid"))
			return;
		const next = code.replace(
			/import\s*\{([^}]+)\}\s*from\s*["']@lucide\/solid["'];?/g,
			(statement, specifiers: string) => {
				const rest: string[] = [];
				const perIcon: string[] = [];
				for (const raw of specifiers.split(",")) {
					const spec = raw.trim();
					if (!spec) continue;
					const [name, alias = name] = spec.split(/\s+as\s+/);
					const file = lucideIconFile(name);
					if (
						!spec.startsWith("type ") &&
						existsSync(`${LUCIDE_ICONS_DIR}${file}.jsx`)
					)
						perIcon.push(`import ${alias} from "@lucide/solid/icons/${file}";`);
					else rest.push(spec);
				}
				if (!perIcon.length) return statement;
				if (rest.length)
					perIcon.push(`import { ${rest.join(", ")} } from "@lucide/solid";`);
				return perIcon.join("\n");
			},
		);
		return next === code ? undefined : { code: next, map: null };
	},
});

export default defineConfig({
	// Chunks load relative to the entry, wherever the plugin directory is served from.
	base: "./",
	plugins: [
		stripDataComponent(),
		lucidePerIconImports(),
		solid({ extensions: [".jsx", ".tsx"] }),
		tailwindcss(),
	],
	resolve: {
		alias: { "~": fileURLToPath(new URL("./src", import.meta.url)) },
	},
	build: {
		// Read by Modules\Spa\AdminPage. Not Vite's default `.vite/`: hidden files aren't shipped.
		outDir: "../build",
		emptyOutDir: true,
		manifest: "manifest.json",
		// The licences of the bundled packages ask for their notices to be shipped.
		license: { fileName: "licenses.md" },
		rollupOptions: { input: "src/main.tsx" },
	},
});
