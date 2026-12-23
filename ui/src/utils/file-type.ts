import { __ } from "~/services/i18n";
import { FileType } from "~/types/explorer";

const EXTENSION_TYPES: Record<string, FileType> = {};
const register = (type: FileType, extensions: string) => {
	for (const ext of extensions.split(" ")) EXTENSION_TYPES[ext] = type;
};
// Images, video and audio: only what the server shows inline (`DownloadStreamer::INLINE_TYPES`).
register(FileType.IMAGE, "png jpg jpeg gif webp svg bmp ico avif");
register(FileType.VIDEO, "mp4 webm mov m4v ogv");
register(FileType.AUDIO, "mp3 wav ogg oga flac m4a aac opus");
register(
	FileType.CODE,
	"js mjs cjs ts mts cts jsx tsx json jsonc py rb php phtml go rs java kt c h cc cpp hpp cs swift sh bash zsh fish ps1 bat cmd yml yaml toml xml html htm css scss sass less sql ini conf cfg env vue svelte lua pl r dart gradle dockerfile makefile lock properties service htaccess po pot",
);
register(FileType.TEXT, "txt md markdown log csv tsv rst rtf text");

const NAME_TYPES: Record<string, FileType> = {
	dockerfile: FileType.CODE,
	makefile: FileType.CODE,
	readme: FileType.TEXT,
	license: FileType.TEXT,
	".gitignore": FileType.CODE,
};

export function detectType(name: string): FileType {
	const lower = name.toLowerCase();
	const extension = lower.slice(lower.lastIndexOf(".") + 1);
	return (
		NAME_TYPES[lower] ??
		(lower.includes(".") ? EXTENSION_TYPES[extension] : undefined) ??
		FileType.UNKNOWN
	);
}

const LABELS: Record<FileType, () => string> = {
	[FileType.FOLDER]: () => __("Folder"),
	[FileType.IMAGE]: () => __("Image"),
	[FileType.TEXT]: () => __("Text"),
	[FileType.CODE]: () => __("Code"),
	[FileType.VIDEO]: () => __("Video"),
	[FileType.AUDIO]: () => __("Audio"),
	[FileType.UNKNOWN]: () => __("File"),
};

export const typeLabel = (type: FileType) => LABELS[type]();
