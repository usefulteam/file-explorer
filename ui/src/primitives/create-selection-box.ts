import { createSignal, onCleanup, type Accessor } from "solid-js";
import type { SelectFn } from "./create-selection";

interface SelectionBox {
	x: number;
	y: number;
	w: number;
	h: number;
}

interface ItemRect {
	id: string;
	left: number;
	top: number;
	right: number;
	bottom: number;
}

const SCROLL_THRESHOLD = 40;
const SCROLL_SPEED = 15;

/** Desktop lasso selection inside a scrollable container. */
export function createSelectionBox(
	container: () => HTMLDivElement | undefined,
	selectedIds: Accessor<string[]>,
	onSelect: SelectFn,
) {
	const [selectionBox, setSelectionBox] = createSignal<SelectionBox | null>(
		null,
	);
	let isLassoing = false;
	let startedOnItem = false;
	let startPos: { x: number; y: number } | null = null;
	let initialSelection: string[] = [];
	let itemRects: ItemRect[] = [];
	let pointerId: number | null = null;
	let scrollRaf: number | null = null;

	const prepareSelection = (keepExisting: boolean) => {
		const el = container();
		if (!el) return;
		initialSelection = keepExisting ? [...selectedIds()] : [];
		itemRects = Array.from(
			el.querySelectorAll<HTMLElement>("[data-item-id]"),
			(node) => ({
				id: node.getAttribute("data-item-id") || "",
				left: node.offsetLeft,
				top: node.offsetTop,
				right: node.offsetLeft + node.offsetWidth,
				bottom: node.offsetTop + node.offsetHeight,
			}),
		);
	};

	const updateSelectionFromBox = (
		x: number,
		y: number,
		w: number,
		h: number,
	) => {
		const inBox = itemRects
			.filter(
				(rect) =>
					!(
						x > rect.right ||
						x + w < rect.left ||
						y > rect.bottom ||
						y + h < rect.top
					),
			)
			.map((rect) => rect.id);

		const combined = Array.from(new Set([...initialSelection, ...inBox]));
		const current = selectedIds();
		const changed =
			combined.length !== current.length ||
			combined.some((id, idx) => id !== current[idx]);
		if (changed) onSelect(combined, "set");
	};

	const applyBox = (currentX: number, currentY: number) => {
		if (!startPos) return;
		const x = Math.min(currentX, startPos.x);
		const y = Math.min(currentY, startPos.y);
		const w = Math.abs(currentX - startPos.x);
		const h = Math.abs(currentY - startPos.y);
		setSelectionBox({ x, y, w, h });
		updateSelectionFromBox(x, y, w, h);
	};

	const cancelScroll = () => {
		if (scrollRaf !== null) cancelAnimationFrame(scrollRaf);
		scrollRaf = null;
	};

	const handlePointerMove = (e: PointerEvent) => {
		const el = container();
		if (!startPos || !el) return;

		const rect = el.getBoundingClientRect();
		const currentX = e.clientX - rect.left + el.scrollLeft;
		const currentY = e.clientY - rect.top + el.scrollTop;

		if (
			!isLassoing &&
			Math.hypot(currentX - startPos.x, currentY - startPos.y) > 5
		)
			isLassoing = true;
		if (!isLassoing) return;

		if (e.cancelable) e.preventDefault();
		applyBox(currentX, currentY);

		// Auto-scroll while the pointer is near the top/bottom edge.
		cancelScroll();
		const scrollLoop = () => {
			if (!isLassoing) return;
			const bounds = el.getBoundingClientRect();
			let delta = 0;
			if (e.clientY < bounds.top + SCROLL_THRESHOLD) delta = -SCROLL_SPEED;
			else if (e.clientY > bounds.bottom - SCROLL_THRESHOLD)
				delta = SCROLL_SPEED;
			if (delta === 0) return;

			el.scrollTop += delta;
			applyBox(currentX, e.clientY - bounds.top + el.scrollTop);
			scrollRaf = requestAnimationFrame(scrollLoop);
		};
		scrollLoop();
	};

	const removeListeners = () => {
		window.removeEventListener("pointermove", handlePointerMove, true);
		window.removeEventListener("pointerup", handlePointerUp, true);
		window.removeEventListener("pointercancel", handlePointerCancel, true);
	};

	/** End the current gesture: release capture, drop listeners and reset state. */
	const endGesture = () => {
		cancelScroll();
		const el = container();
		if (pointerId !== null && el?.hasPointerCapture(pointerId)) {
			try {
				el.releasePointerCapture(pointerId);
			} catch {
				// Pointer capture may already be released.
			}
		}
		removeListeners();
		isLassoing = false;
		setSelectionBox(null);
		startPos = null;
		pointerId = null;
	};

	// The browser took over the pointer (scroll, gesture, lost contact): drop the lasso
	// but keep whatever is selected.
	const handlePointerCancel = (e: PointerEvent) => {
		if (e.pointerId === pointerId) endGesture();
	};

	const handlePointerUp = (e: PointerEvent) => {
		if (pointerId !== null && e.pointerId !== pointerId) return;

		// Not `e.target`: the captured pointer makes that the container, even on an item.
		if (!isLassoing && startPos && !startedOnItem) onSelect([], "set");

		if (isLassoing) {
			// Swallow the click that follows the lasso so it does not clear the selection.
			const stopNextClick = (ev: MouseEvent) => {
				ev.stopPropagation();
				ev.preventDefault();
				window.removeEventListener("click", stopNextClick, true);
			};
			window.addEventListener("click", stopNextClick, true);
			setTimeout(
				() => window.removeEventListener("click", stopNextClick, true),
				150,
			);
		}

		endGesture();
	};

	const handlePointerDown = (e: PointerEvent) => {
		const el = container();
		if (e.button !== 0 || !el) return;

		const target = e.target as HTMLElement;
		const onItem = !!target.closest("[data-item-id]");
		if (onItem && e.pointerType === "mouse") return;

		// A previous gesture that never got its pointerup/pointercancel.
		if (startPos) endGesture();

		// Capture is best-effort: it throws InvalidStateError when the pointer is no longer
		// active (e.g. a touch the browser already cancelled). The window listeners below
		// track the gesture either way.
		try {
			el.setPointerCapture(e.pointerId);
		} catch {
			// Continue without capture.
		}
		pointerId = e.pointerId;

		const rect = el.getBoundingClientRect();
		startPos = {
			x: e.clientX - rect.left + el.scrollLeft,
			y: e.clientY - rect.top + el.scrollTop,
		};

		isLassoing = false;
		startedOnItem = onItem;
		prepareSelection(e.ctrlKey || e.metaKey);

		window.addEventListener("pointermove", handlePointerMove, true);
		window.addEventListener("pointerup", handlePointerUp, true);
		window.addEventListener("pointercancel", handlePointerCancel, true);
	};

	onCleanup(() => {
		cancelScroll();
		removeListeners();
	});

	return { handlePointerDown, selectionBox };
}
