import { onSettled } from "solid-js";

export const hasFiles = (e: DragEvent) =>
	!!e.dataTransfer?.types.includes("Files");

/** Without this, the browser leaves the page to open a file that is dropped beside the file list. */
export function createDropGuard() {
	onSettled(() => {
		const handleDragOver = (e: DragEvent) => {
			if (e.defaultPrevented || !hasFiles(e)) return;
			e.preventDefault();
			e.dataTransfer!.dropEffect = "none";
		};
		const handleDrop = (e: DragEvent) => {
			if (hasFiles(e)) e.preventDefault();
		};
		window.addEventListener("dragover", handleDragOver);
		window.addEventListener("drop", handleDrop);
		return () => {
			window.removeEventListener("dragover", handleDragOver);
			window.removeEventListener("drop", handleDrop);
		};
	});
}
