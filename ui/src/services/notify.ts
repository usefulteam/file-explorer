import { createSignal } from "solid-js";
import { __ } from "./i18n";

// App-wide toast notifications.

export interface Toast {
	id: number;
	message: string;
	kind: "error" | "info";
}

const [toasts, setToasts] = createSignal<Toast[]>([]);
let nextId = 1;

export { toasts };

export const dismissToast = (id: number) =>
	setToasts((list) => list.filter((t) => t.id !== id));

export function notify(message: string, kind: Toast["kind"] = "info") {
	const id = nextId++;
	setToasts((list) => [...list.slice(-3), { id, message, kind }]);
	setTimeout(() => dismissToast(id), kind === "error" ? 7000 : 3500);
}

/** Show a failed operation. */
export function notifyError(error: unknown) {
	console.error(error);
	notify(
		error instanceof Error && error.message
			? error.message
			: __("Something went wrong"),
		"error",
	);
}
