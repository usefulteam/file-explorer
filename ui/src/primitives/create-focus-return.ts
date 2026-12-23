import { onSettled } from "solid-js";

/**
 * For dialogs: move the focus into the dialog, and back to where it was once the dialog is closed.
 * What's behind the dialog must be `inert`, which keeps the Tab key inside.
 */
export function createFocusReturn(target: () => HTMLElement | undefined) {
	onSettled(() => {
		const previous = document.activeElement;
		target()?.focus();
		return () =>
			// Once the page behind is no longer inert.
			requestAnimationFrame(() => {
				const isLost =
					!document.activeElement || document.activeElement === document.body;
				if (isLost && previous instanceof HTMLElement) previous.focus();
			});
	});
}
