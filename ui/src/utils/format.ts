const SIZE_UNITS = ["B", "KB", "MB", "GB", "TB"];

export const formatSize = (bytes?: number) => {
	if (bytes === undefined) return "--";
	if (bytes === 0) return "0 B";
	const i = Math.min(
		Math.floor(Math.log(bytes) / Math.log(1024)),
		SIZE_UNITS.length - 1,
	);
	return `${parseFloat((bytes / 1024 ** i).toFixed(1))} ${SIZE_UNITS[i]}`;
};

const format = (dateString: string, print: (date: Date) => string) =>
	dateString ? print(new Date(dateString)) : "--";

/** Short date + time, e.g. "3/21/2024 10:05 AM". */
export const formatDateShort = (dateString: string) =>
	format(
		dateString,
		(date) =>
			`${date.toLocaleDateString()} ${date.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" })}`,
	);

export const formatDateLong = (dateString: string) =>
	format(dateString, (date) => date.toLocaleString());

export const formatDate = (dateString: string) =>
	format(dateString, (date) => date.toLocaleDateString());
