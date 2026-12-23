import { createSignal } from "solid-js";
import { fileService } from "~/services/file-service";
import { notifyError } from "~/services/notify";
import { ROOT_ID } from "~/types/explorer";
import { parentOf } from "~/utils/path";

/**
 * @param onChange Called after every change of the current path — the explicit
 *   hook for loading the new location (instead of an effect watching the path).
 */
export function createNavigation(
	onChange: (id: string) => void,
	initialPath = ROOT_ID,
) {
	const [currentPathId, setCurrentPathId] = createSignal(initialPath);
	const [history, setHistory] = createSignal<string[]>([initialPath]);
	const [historyIndex, setHistoryIndex] = createSignal(0);

	const navigate = (id: string) => {
		if (id === currentPathId()) return;
		const next = [...history().slice(0, historyIndex() + 1), id];
		setHistory(next);
		setHistoryIndex(next.length - 1);
		setCurrentPathId(id);
		onChange(id);
	};

	const navigateToPath = async (pathString: string) => {
		try {
			const id = await fileService.resolvePath(pathString);
			if (!id) return false;
			navigate(id);
			return true;
		} catch (error) {
			notifyError(error);
			return false;
		}
	};

	const goTo = (index: number) => {
		const id = history()[index];
		const changed = id !== currentPathId();
		setHistoryIndex(index);
		setCurrentPathId(id);
		if (changed) onChange(id);
	};

	const goBack = () => {
		if (historyIndex() > 0) goTo(historyIndex() - 1);
	};

	const goForward = () => {
		if (historyIndex() < history().length - 1) goTo(historyIndex() + 1);
	};

	const goUp = () => {
		if (currentPathId() !== ROOT_ID) navigate(parentOf(currentPathId()));
	};

	return {
		currentPathId,
		canGoBack: () => historyIndex() > 0,
		canGoForward: () => historyIndex() < history().length - 1,
		navigate,
		navigateToPath,
		goBack,
		goForward,
		goUp,
	};
}
