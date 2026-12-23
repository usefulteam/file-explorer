import { Check } from "@lucide/solid";
import type { JSX } from "@solidjs/web";
import { onCleanup, Show } from "solid-js";
import type { FileSystemItem, SelectMode } from "~/types/explorer";

interface FileItemProps {
	item: FileSystemItem;
	isSelected: boolean;
	isFocused: boolean;
	isSelectMode: boolean;
	isCut: boolean;
	isDropTarget: boolean;
	/** Layout classes for the current view mode. */
	class: string;
	children: JSX.Element;
	onSelect: (id: string, mode: SelectMode) => void;
	onOpen: (item: FileSystemItem) => void;
	onContextMenu: (id: string, x: number, y: number) => void;
	onDragStart: (id: string, startPoint: { x: number; y: number }) => void;
}

const LONG_PRESS_MS = 500;
const DOUBLE_TAP_MS = 350;
const DRAG_THRESHOLD_PX = 10;
const TOUCH_SLOP_PX = 8;

export default function FileItem(props: FileItemProps) {
	let longPressTimer: ReturnType<typeof setTimeout> | null = null;
	let touchStart: { x: number; y: number; time: number } | null = null;
	let lastTapTime = 0;
	let longPressTriggered = false;
	let isDragging = false;

	const clearLongPress = () => {
		if (longPressTimer) clearTimeout(longPressTimer);
		longPressTimer = null;
	};
	const cancelTouch = () => {
		clearLongPress();
		touchStart = null;
	};
	onCleanup(clearLongPress);

	const handleContextMenu = (e: MouseEvent) => {
		e.preventDefault();
		e.stopPropagation();
		if (!props.isSelected) props.onSelect(props.item.id, "set");
		props.onContextMenu(props.item.id, e.clientX, e.clientY);
	};

	const handleClick = (e: MouseEvent) => {
		e.stopPropagation();
		if (isDragging) return;
		if (props.isSelectMode) return props.onSelect(props.item.id, "toggle");
		const mode: SelectMode = e.shiftKey
			? "range"
			: e.ctrlKey || e.metaKey
				? "toggle"
				: "set";
		props.onSelect(props.item.id, mode);
	};

	const handlePointerDown = (e: PointerEvent) => {
		if (e.pointerType !== "mouse" || e.button !== 0) return;
		const start = { x: e.clientX, y: e.clientY };
		isDragging = false;

		const handleWindowMove = (ev: PointerEvent) => {
			if (
				!isDragging &&
				Math.hypot(ev.clientX - start.x, ev.clientY - start.y) >
					DRAG_THRESHOLD_PX
			) {
				isDragging = true;
				props.onDragStart(props.item.id, start);
			}
		};

		const handleWindowUp = () => {
			window.removeEventListener("pointermove", handleWindowMove);
			window.removeEventListener("pointerup", handleWindowUp);
			// Let the click that follows a drag see `isDragging` and ignore itself.
			setTimeout(() => (isDragging = false), 50);
		};

		window.addEventListener("pointermove", handleWindowMove);
		window.addEventListener("pointerup", handleWindowUp);
	};

	const handleTouchStart = (e: TouchEvent) => {
		if (e.touches.length > 1) return;
		const touch = e.touches[0];
		touchStart = { x: touch.clientX, y: touch.clientY, time: Date.now() };
		longPressTriggered = false;
		longPressTimer = setTimeout(() => {
			longPressTriggered = true;
			navigator.vibrate?.(40);
		}, LONG_PRESS_MS);
	};

	const handleTouchMove = (e: TouchEvent) => {
		if (!touchStart) return;
		const touch = e.touches[0];
		if (
			Math.abs(touch.clientX - touchStart.x) > TOUCH_SLOP_PX ||
			Math.abs(touch.clientY - touchStart.y) > TOUCH_SLOP_PX
		)
			// Scrolling, not a tap.
			cancelTouch();
	};

	const handleTouchEnd = (e: TouchEvent) => {
		clearLongPress();
		const start = touchStart;
		touchStart = null;
		if (!start) return;

		if (longPressTriggered) {
			e.preventDefault();
			if (!props.isSelected) props.onSelect(props.item.id, "toggle");
			props.onContextMenu(props.item.id, start.x, start.y);
			return;
		}

		if (Date.now() - start.time >= LONG_PRESS_MS) return;

		if (props.isSelectMode) {
			e.preventDefault();
			props.onSelect(props.item.id, "toggle");
			return;
		}

		const now = Date.now();
		if (now - lastTapTime < DOUBLE_TAP_MS) {
			e.preventDefault();
			props.onOpen(props.item);
			lastTapTime = 0;
		} else {
			props.onSelect(props.item.id, "set");
			lastTapTime = now;
		}
	};

	const stateClass = () =>
		[
			"group relative cursor-pointer rounded-lg border select-none",
			props.class,
			props.isCut && "opacity-50",
			props.isSelected
				? "bg-item-selected border-item-selected-border shadow-xs"
				: "hover:bg-item-hover border-transparent",
			props.isDropTarget
				? "outline-accent bg-item-selected z-10 outline-2 outline-dashed"
				: props.isFocused && "outline-accent/50 outline -outline-offset-2",
		]
			.filter(Boolean)
			.join(" ");

	return (
		<div
			data-component="FileItem"
			data-item-id={props.item.id}
			role="option"
			aria-selected={props.isSelected ? "true" : "false"}
			title={props.item.id}
			onClick={handleClick}
			onDblClick={(e) => {
				e.stopPropagation();
				props.onOpen(props.item);
			}}
			onContextMenu={handleContextMenu}
			onTouchStart={handleTouchStart}
			onTouchMove={handleTouchMove}
			onTouchEnd={handleTouchEnd}
			onTouchCancel={cancelTouch}
			onPointerDown={handlePointerDown}
			class={stateClass()}
		>
			<Show when={props.isSelectMode}>
				<div class="pointer-events-none absolute top-1.5 right-1.5 z-10">
					<div
						class={`flex h-5 w-5 items-center justify-center rounded-full border ${
							props.isSelected
								? "border-accent bg-accent text-accent-text shadow-xs"
								: "border-secondary/40 bg-main/80"
						}`}
					>
						<Show when={props.isSelected}>
							<Check class="h-3.5 w-3.5" strokeWidth={3} />
						</Show>
					</div>
				</div>
			</Show>
			{props.children}
		</div>
	);
}
