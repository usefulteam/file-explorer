## API Response Examples

Below are example requests demonstrating how to interact with each API endpoint.

### List Files

List files and directories in a specified path.

`GET /wp-json/file-explorer/v1/files`

| URL Query Params | Required | Value Example                                |
| ---------------- | -------- | -------------------------------------------- |
| `path`           | No       | `"/wp-content/images"`                       |
| `include_hidden` | No       | Either: `"0"`, `"1"`, `"true"`, or `"false"` |
| `recursive`      | No       | Either: `"0"`, `"1"`, `"true"`, or `"false"` |

**cURL example:**

```bash
# List files in root directory:
curl -X GET "https://your-domain.com/wp-json/file-explorer/v1/files" \
  -H "Authorization: Bearer YOUR_TOKEN_HERE" \
	-H "Content-Type: application/json"

# List files in a specific directory:
curl -X GET "https://your-domain.com/wp-json/file-explorer/v1/files?path=/wp-content/images" \
  -H "Authorization: Bearer YOUR_TOKEN_HERE" \
	-H "Content-Type: application/json"

# Using all optional URL query params:
curl -X GET "https://your-domain.com/wp-json/file-explorer/v1/files?path=/wp-content/images&include_hidden=true&recursive=true" \
  -H "Authorization: Bearer YOUR_TOKEN_HERE" \
	-H "Content-Type: application/json"

```

**Success response example (200):**
```json
{
  "success": true,
  "message": "Directory content retrieved successfully.",
  "data": [
		{
			"name": "image.jpg",
			"wppath": "/wp-content/images/image.jpg",
			"permsn": "0644",
			"size": 245760,
			"lastmodunix": 1703097600,
			"type": "image/jpeg",
			"files": null,
		}
		{
			"name": "some-dir",
			"wppath": "wp-content/images/some-dir",
			"permsn": "0755",
			"size": 4096,
			"lastmodunix": 1703097600,
			"type": "d",
			"files": null,
		}
  ]
}
```

**Error response example (400):**
```json
{
  "success": false,
  "message": "Provided path is not a directory.",
  "data": null
}
```

### Rename File or Directory

Rename a file or directory to a new name.

`PATCH /wp-json/file-explorer/v1/files?action=rename`

| Request Body Params | Required | Value Example                        |
| ------------------- | -------- | ------------------------------------ |
| `path`              | Yes      | `"/wp-content/images/old-image.jpg"` |
| `new-name`          | Yes      | `"new-image"`                        |

**cURL example:**

```bash
# Rename a file
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=rename" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/images/old-image.jpg",
    "new_name": "new-image.jpg"
  }'

# Rename a directory
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=rename" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "/wp-content/documents/old-dir",
    "new_name": "new-dir"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File or directory renamed successfully.",
  "data": {
		"name": "new-image.jpg",
		"wppath": "/wp-content/images/new-image.jpg",
		"permsn": "0644",
		"size": 245760,
		"lastmodunix": 1703097600,
		"type": "image/jpeg",
		"files": null,
	}
}
```

**Error response example (409):**
```json
{
  "success": false,
  "message": "Target path already exists.",
  "data": null
}
```

### Delete File or Directory

Delete a file or directory from the server

`DELETE /wp-json/file-explorer/v1/files?path=path-to-item-to-delete`

| URL Query Params | Required | Value Example                             |
| ---------------- | -------- | ----------------------------------------- |
| `path`           | Yes      | `/wp-content/documents/some-document.pdf` |

**cURL example:**

```bash
# Delete a file
curl -X DELETE \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?path=/wp-content/documents/some-document.pdf" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"

# Delete a directory
curl -X DELETE \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?path=/wp-content/documents" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN"
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File or directory deleted successfully.",
}
```

**Error response example (404):**
```json
{
  "success": false,
  "message": "File or directory not found.",
}
```

### Copy File or Directory

Copy a file or directory.

`POST /wp-json/file-explorer/v1/files?action=copy`

| Request Body Params | Required | Value Example                         |
| ------------------- | -------- | ------------------------------------- |
| `path`              | Yes      | `"/wp-content/images/image.jpg"`      |
| `destination`       | Yes      | `"/wp-content/backups/new-image.jpg"` |
| `overwrite`         | No       | Either: `0`, `1`, `true`, or `false`  |

**cURL example:**

```bash
# Copy a file
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=copy" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/images/image.jpg",
    "destination": "/wp-content/backups/new-image.jpg"
  }'

# Copy a directory
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=copy" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/source-folder",
    "destination": "/wp-content/copied-folder",
		"overwrite": true
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File or directory copied successfully.",
  "data": {
		"name": "new-image.jpg",
		"wppath": "/wp-content/backups/new-image.jpg",
		"permsn": "0644",
		"size": 245760,
		"lastmodunix": 1703097600,
		"type": "image/jpeg",
		"files": null,
	}
}
```

**Error response example (409):**
```json
{
  "success": false,
  "message": "File or directory already exists at destination.",
  "data": null
}
```

### Move File or Directory

Move a file or directory to another location.

The `destination` param in body request should contain the new path,
including the new name.

`PATCH /wp-json/file-explorer/v1/files?action=move`

| Request Body Params | Required | Value Example                        |
| ------------------- | -------- | ------------------------------------ |
| `path`              | Yes      | `"/wp-content/images/image.jpg"`     |
| `destination`       | Yes      | `"/wp-content/backups/image.jpg"`    |
| `overwrite`         | No       | Either: `0`, `1`, `true`, or `false` |

**cURL example:**

```bash
# Move a file
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=move" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/images/image.jpg",
    "destination": "/wp-content/backups/image.jpg"
  }'

# Move "documents" directory from "wp-content" to "wp-content/themes".
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=move" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/documents",
    "destination": "/wp-content/themes/documents",
		"overwrite": true
  }'

# Move "documents" directory from "wp-content" to "wp-content/themes" and rename it to "new-documents".
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=move" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/documents",
    "destination": "/wp-content/themes/new-documents",
		"overwrite": true
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File or directory moved successfully.",
  "data": {
		"name": "image.jpg",
		"wppath": "/wp-content/backups/image.jpg",
		"permsn": "0644",
		"size": 245760,
		"lastmodunix": 1703097600,
		"type": "image/jpeg",
		"files": null,
	}
}
```

**Error response example (404):**
```json
{
  "success": false,
  "message": "Source does not exist.",
  "data": null
}
```

### Upload Single File

Upload a single file to the server

`POST /wp-json/file-explorer/v1/files?action=upload`

| Request Body Params | Required | Value Example              |
| ------------------- | -------- | -------------------------- |
| `destination`       | No       | `"/wp-content/assets-dir"` |

**cURL example:**

```bash
# Upload a file to WordPress's default upload directory
curl -X POST "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=upload" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -F "file=@/path/to/your/file.jpg"

# Upload a file to a specific directory
curl -X POST "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=upload" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -F "file=@/path/to/your/file.jpg" \n
	-d '{
		"destination": "/wp-content/assets-dir"
  }'

```

**Success response example (200):**
```json
{
  "success": true,
  "message": "File uploaded successfully.",
	"data": {
		"name": "file.jpg",
		"wppath": "wp-content/uploads/2025/01/file.jpg",
		"permsn": "0644",
		"size": 245760,
		"lastmodunix": 1703097600,
		"type": "image/jpeg",
		"files": null,
	}
}
```

**Error response example (400):**
```json
{
  "success": false,
  "message": "No file uploaded.",
  "data": null
}
```

### Upload Multiple Files

Upload multiple files to the server in a single request.

`POST /wp-json/file-explorer/v1/files?action=batch-upload`

| Request Body Params | Required | Value Example              |
| ------------------- | -------- | -------------------------- |
| `destination`       | No       | `"/wp-content/assets-dir"` |

**cURL example:**

```bash
# Upload multiple files to WordPress's default upload directory
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=batch-upload" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -F "files[]=@/path/to/file1.jpg" \
  -F "files[]=@/path/to/file2.png"

# Upload multiple files to a specific directory
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=batch-upload" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -F "files[]=@/path/to/file1.jpg" \
  -F "files[]=@/path/to/file2.png" \
	-d '{
		"destination": "/wp-content/assets-dir"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "All files uploaded successfully.",
  "data": [
		{
			"name": "file1.jpg",
			"wppath": "wp-content/uploads/2025/01/file1.jpg",
			"permsn": "0644",
			"size": 245760,
			"lastmodunix": 1703097600,
			"type": "image/jpeg",
			"files": null,
		},
		{
			"name": "file1.jpg",
			"wppath": "wp-content/uploads/2025/01/file2.png",
			"permsn": "0644",
			"size": 245760,
			"lastmodunix": 1703097600,
			"type": "image/jpeg",
			"files": null,
		}
  ]
}
```

**Partial success response example (207):**
```json
{
  "success": true,
  "message": "Some files were uploaded successfully.",
  "data": [
    {
			"name": "file1.jpg",
			"wppath": "wp-content/uploads/2025/01/file1.jpg",
			"permsn": "0644",
			"size": 245760,
			"lastmodunix": 1703097600,
			"type": "image/jpeg",
			"files": null,
		},
    {
      "code": "upload_failed",
      "message": "File upload failed: Invalid file type.",
      "data": null
    }
  ]
}
```

**Failed response example (500):**
```json
{
  "success": true,
  "message": "Files upload failed.",
  "data": [
    {
      "code": "upload_failed",
      "message": "File upload failed: Invalid file type.",
      "data": null
    },
    {
      "code": "upload_failed",
      "message": "File upload failed: Invalid file type.",
      "data": null
    }
  ]
}
```

### Create Archive

Create a zip archive from selected files and directories

`POST /wp-json/file-explorer/v1/archives?action=create`

| Request Body Params | Required | Value Example                                                        |
| ------------------- | -------- | -------------------------------------------------------------------- |
| `paths`             | Yes      | `["wp-content/documents/file1.jpg", "wp-content/documents/folder1"]` |
| `destination`       | Yes      | `"/wp-content/documents/my-arcive.zip"`                              |

**cURL example:**

```bash
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/archives?action=create" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "paths": [
      "wp-content/documents/file1.jpg",
      "wp-content/documents/file2.pdf",
      "wp-content/documents/folder1",
      "wp-content/documents/folder2",
    ],
    "destination": "/wp-content/documents/my-arcive.zip"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "Files archived successfully.",
	"data": {
		"name": "my-archive.zip",
		"wppath": "/wp-content/documents/my-arcive.zip",
		"permsn": "0644",
		"size": 245760,
		"lastmodunix": 1703097600,
		"type": "image/jpeg",
		"files": null,
	}
}
```

**Error response example (409):**
```json
{
  "success": false,
  "message": "Archive already exists.",
  "data": null
}
```

### Extract Archive

Extract a zip archive to a specified destination directory

`POST /wp-json/file-explorer/v1/archives?action=extract`

| Request Body Params | Required | Value Example                           |
| ------------------- | -------- | --------------------------------------- |
| `path`              | Yes      | `"/wp-content/documents/my-arcive.zip"` |
| `destination`       | Yes      | `"/wp-content/uploads/extracted"`       |

**cURL example:**

```bash
curl -X POST \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/archives?action=extract" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
	-d '{
		"path": "/wp-content/documents/my-arcive.zip",
    "destination": "/wp-content/uploads/extracted"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "Archive extracted successfully.",
  "data": {
    "dir": "/wp-content/uploads/extracted/2024",
    "items": [
			{
				"name": "file1.jpg",
				"wppath": "/wp-content/uploads/extracted/file1.jpg",
				"permsn": "0644",
				"size": 245760,
				"lastmodunix": 1703097600,
				"type": "image/jpeg",
				"files": null,
			},
			{
				"name": "file2.pdf",
				"wppath": "/wp-content/uploads/extracted/file2.pdf",
				"permsn": "0644",
				"size": 245760,
				"lastmodunix": 1703097600,
				"type": "application/pdf",
				"files": null,
			},
			{
				"name": "folder1",
				"wppath": "/wp-content/uploads/extracted/folder1",
				"permsn": "0755",
				"size": 245760,
				"lastmodunix": 1703097600,
				"type": "d",
				"files": null,
			},
			{
				"name": "folder2",
				"wppath": "/wp-content/uploads/extracted/folder2",
				"permsn": "0755",
				"size": 245760,
				"lastmodunix": 1703097600,
				"type": "d",
				"files": null,
			}
    ]
  }
}
```

**Error response example (404):**
```json
{
  "success": false,
  "message": "ZIP file does not exist.",
  "data": null
}
```

### Change File Permissions

Change permissions of a file or directory.

`PATCH /wp-json/file-explorer/v1/files?action=chmod`

| Request Body Params | Required | Value Example                                |
| ------------------- | -------- | -------------------------------------------- |
| `path`              | Yes      | `"/wp-content/custom-dir"`                   |
| `mode`              | Yes      | `"0755"`                                     |
| `recursive`         | No       | Either: `"0"`, `"1"`, `"true"`, or `"false"` |

**cURL example:**

```bash
# Update permissions for a file.
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=chmod" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/public/images/image.jpg",
    "mode": "0644"
  }'

# Update permissions for a directory.
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=chmod" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/custom-dir",
    "mode": "0755"
  }'

# Update permissions for a directory and recursively for subdirectories and files (not recommended).
curl -X PATCH \
  "https://your-wordpress-site.com/wp-json/file-explorer/v1/files?action=chmod" \
  -H "Authorization: Bearer YOUR_JWT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
		"path": "/wp-content/custom-dir",
    "mode": "0664"
  }'
```

**Success response example (200):**
```json
{
  "success": true,
  "message": "Permissions updated successfully.",
  "data": {
		"name": "custom-dir",
		"wppath": "wp-content/custom-dir",
		"permsn": "0755",
		"size": 4096,
		"lastmodunix": 1703097600,
		"type": "d",
		"files": null,
	}
}
```

**Error response example (400):**
```json
{
  "success": false,
  "message": "Invalid permission value: 0123abcde755",
  "data": null
}
```
