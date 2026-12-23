import { onSettled } from "solid-js";

/** Run `onEscape` when Escape is pressed, for as long as the calling component is mounted. */
export function createEscapeKey(onEscape: () => void) {
	onSettled(() => {
		const handleKeyDown = (e: KeyboardEvent) => {
			if (e.key === "Escape" && !e.defaultPrevented) onEscape();
		};
		window.addEventListener("keydown", handleKeyDown);
		return () => window.removeEventListener("keydown", handleKeyDown);
	});
}
