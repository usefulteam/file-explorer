import { onSettled } from "solid-js";

/** Let the browser ask before the page is closed or reloaded while `isNeeded` says so. */
export function createLeaveWarning(isNeeded: () => boolean) {
	onSettled(() => {
		const handleBeforeUnload = (e: BeforeUnloadEvent) => {
			if (isNeeded()) e.preventDefault();
		};
		window.addEventListener("beforeunload", handleBeforeUnload);
		return () => window.removeEventListener("beforeunload", handleBeforeUnload);
	});
}
