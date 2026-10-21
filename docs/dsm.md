# Panduan Lengkap Synology File Station REST API

Dokumentasi ringkas (*cheatsheet*) untuk integrasi **Synology DSM File Station API** (studi kasus: `https://nas-sdm.ipb.ac.id:5001`).

---

## 1. Konfigurasi Dasar (Base Endpoint)

Semua request diarahkan ke *Base URL* berikut:

- **Info API:** `https://nas-sdm.ipb.ac.id:5001/webapi/query.cgi`
- **Auth (DSM 6.x):** `https://nas-sdm.ipb.ac.id:5001/webapi/auth.cgi`
- **Operasi File (Entry):** `https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi`

> **Catatan:** Setiap request setelah login wajib menyertakan parameter `&_sid=<SESSION_ID>` di akhir URL.

---

## 2. Tabel Ringkasan Cheatsheet API

| Fitur / Aksi | Nama `api` | `version` | `method` | HTTP Method |
| :--- | :--- | :---: | :--- | :---: |
| **Cek Versi API** | `SYNO.API.Info` | `1` | `query` | GET |
| **Login** | `SYNO.API.Auth` | `3` / `6` | `login` | GET / POST |
| **Logout** | `SYNO.API.Auth` | `3` / `6` | `logout` | GET |
| **List Shared Folder** | `SYNO.FileStation.List` | `2` | `list_share` | GET |
| **List Isi Folder** | `SYNO.FileStation.List` | `2` | `list` | GET |
| **Info Detail File** | `SYNO.FileStation.List` | `2` | `getinfo` | GET |
| **Buat Folder** | `SYNO.FileStation.CreateFolder` | `2` | `create` | GET / POST |
| **Rename File/Folder** | `SYNO.FileStation.Rename` | `2` | `rename` | GET / POST |
| **Download File** | `SYNO.FileStation.Download` | `2` | `download` | GET |
| **Upload File** | `SYNO.FileStation.Upload` | `2` | `upload` | **POST** (`multipart/form-data`) |
| **Hapus File/Folder** | `SYNO.FileStation.Delete` | `2` | `delete` / `start` | GET / POST |
| **Copy / Move** | `SYNO.FileStation.CopyMove` | `3` | `start` / `status` | GET / POST |
| **Pencarian File** | `SYNO.FileStation.Search` | `2` | `start` / `list` | GET / POST |
| **Buat Public Link** | `SYNO.FileStation.Sharing` | `3` | `create` / `list` | GET / POST |

---

## 3. Detail Penggunaan Tiap Endpoint

### A. Autentikasi (`SYNO.API.Auth`)

#### 1. Login (Mendapatkan `sid`)
- **API:** `SYNO.API.Auth` | **Version:** `3` | **Method:** `login`
- **URL Request:**
  ```http
  GET [https://nas-sdm.ipb.ac.id:5001/webapi/auth.cgi?api=SYNO.API.Auth&version=3&method=login&account=USERNAME&passwd=PASSWORD&session=FileStation&format=sid](https://nas-sdm.ipb.ac.id:5001/webapi/auth.cgi?api=SYNO.API.Auth&version=3&method=login&account=USERNAME&passwd=PASSWORD&session=FileStation&format=sid)
  ```
- **Response Sukses:**
  ```json
  {
    "data": {
      "sid": "aBcDeFgHiJkLmNoPqRsTuVwXyZ"
    },
    "success": true
  }
  ```

#### 2. Logout (Menghapus Sesi `sid`)
- **API:** `SYNO.API.Auth` | **Version:** `3` | **Method:** `logout`
- **URL Request:**
  ```http
  GET [https://nas-sdm.ipb.ac.id:5001/webapi/auth.cgi?api=SYNO.API.Auth&version=3&method=logout&session=FileStation&_sid=SID_KAMU](https://nas-sdm.ipb.ac.id:5001/webapi/auth.cgi?api=SYNO.API.Auth&version=3&method=logout&session=FileStation&_sid=SID_KAMU)
  ```

---

### B. Melihat Folder & File (`SYNO.FileStation.List`)

#### 1. Menampilkan Daftar Root Shared Folder (`list_share`)
- **URL Request:**
  ```http
  GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.List&version=2&method=list_share&additional=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.List&version=2&method=list_share&additional=)["real_path","size","owner","time","perm"]&_sid=SID_KAMU
  ```

#### 2. Menampilkan Isi di Dalam Folder (`list`)
- **Parameter Penting:**
  - `folder_path`: Path lengkap diawali `/` (contoh: `/dokumen_sdm/2026`).
  - `filetype`: `all` (semua), `file` (hanya file), atau `dir` (hanya folder).
  - `offset`: `0` (awal data), `limit`: `100` (jumlah per halaman).
  - `additional`: `["real_path","size","owner","time","perm","type"]`.
- **URL Request:**
  ```http
  GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.List&version=2&method=list&folder_path=/nama_folder&additional=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.List&version=2&method=list&folder_path=/nama_folder&additional=)["size","time","type"]&_sid=SID_KAMU
  ```

#### 3. Menampilkan Metadata File Spesifik (`getinfo`)
- **URL Request:**
  ```http
  GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.List&version=2&method=getinfo&path=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.List&version=2&method=getinfo&path=)["/nama_folder/dokumen.pdf"]&additional=["size","time","perm"]&_sid=SID_KAMU
  ```

---

### C. Membuat Folder Baru (`SYNO.FileStation.CreateFolder`)

- **API:** `SYNO.FileStation.CreateFolder` | **Version:** `2` | **Method:** `create`
- **Parameter:**
  - `folder_path`: Lokasi folder induk (`"/nama_folder"`).
  - `name`: Nama folder baru (`"folder_baru"`).
  - `force_parent`: `true` (otomatis buat folder induk jika belum ada) / `false`.
- **URL Request:**
  ```http
  GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.CreateFolder&version=2&method=create&folder_path=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.CreateFolder&version=2&method=create&folder_path=)"/nama_folder"&name="folder_baru"&force_parent=true&_sid=SID_KAMU
  ```

---

### D. Mengubah Nama File / Folder (`SYNO.FileStation.Rename`)

- **API:** `SYNO.FileStation.Rename` | **Version:** `2` | **Method:** `rename`
- **Parameter:**
  - `path`: Array path lama (`["/nama_folder/lama.pdf"]`).
  - `name`: Array nama baru tanpa path (`["baru.pdf"]`).
- **URL Request:**
  ```http
  GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Rename&version=2&method=rename&path=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Rename&version=2&method=rename&path=)["/nama_folder/lama.pdf"]&name=["baru.pdf"]&_sid=SID_KAMU
  ```

---

### E. Download File (`SYNO.FileStation.Download`)

- **API:** `SYNO.FileStation.Download` | **Version:** `2` | **Method:** `download`
- **Parameter:**
  - `path`: Array path file/folder yang ingin diunduh (`["/nama_folder/dokumen.pdf"]`). Jika lebih dari 1 file atau berupa folder, otomatis diunduh sebagai `.zip`.
  - `mode`: `"download"` (unduh file) atau `"open"` (buka *inline* di browser).
- **URL Request:**
  ```http
  GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Download&version=2&method=download&path=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Download&version=2&method=download&path=)["/nama_folder/dokumen.pdf"]&mode="download"&_sid=SID_KAMU
  ```

---

### F. Upload File (`SYNO.FileStation.Upload`)

> **PENTING:** Upload wajib menggunakan HTTP **`POST`** dengan Content-Type `multipart/form-data`. Parameter `file` (binary) **WAJIB** ditaruh di urutan paling bawah di dalam *form-data body*.

- **URL Endpoint:**
  ```http
  POST [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Upload&version=2&method=upload&_sid=SID_KAMU](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Upload&version=2&method=upload&_sid=SID_KAMU)
  ```
- **Body (`multipart/form-data`) — Urutan Wajib:**
  1. `path`: `/nama_folder/tujuan`
  2. `create_parents`: `true`
  3. `overwrite`: `true`
  4. `file`: `@/lokasi/file/lokal/dokumen.pdf` *(Binary File)*

- **Contoh via `cURL`:**
  ```bash
  curl -k -X POST "[https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Upload&version=2&method=upload&_sid=SID_KAMU](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Upload&version=2&method=upload&_sid=SID_KAMU)" \
    -F "path=/nama_folder/tujuan" \
    -F "create_parents=true" \
    -F "overwrite=true" \
    -F "file=@./dokumen.pdf"
  ```

---

### G. Menghapus File / Folder (`SYNO.FileStation.Delete`)

#### 1. Hapus Langsung / Synchronous (`method=delete`)
Cocok untuk menghapus 1 atau beberapa file berukuran kecil secara langsung:
```http
GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Delete&version=2&method=delete&path=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Delete&version=2&method=delete&path=)["/nama_folder/sampah.pdf"]&_sid=SID_KAMU
```

#### 2. Hapus Background / Asynchronous (`method=start`)
Cocok untuk menghapus direktori besar:
```http
GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Delete&version=2&method=start&path=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Delete&version=2&method=start&path=)["/nama_folder/folder_besar"]&_sid=SID_KAMU
```

---

### H. Copy & Move File/Folder (`SYNO.FileStation.CopyMove`)

Berjalan secara *asynchronous* menggunakan `taskid`.

- **Parameter `remove_src`:**
  - `false` = **Copy** (Salin)
  - `true` = **Move** (Pindahkan / Cut)

#### 1. Mulai Proses Copy/Move (`method=start`)
```http
GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.CopyMove&version=3&method=start&path=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.CopyMove&version=3&method=start&path=)["/folder_asal/file.pdf"]&dest_folder_path="/folder_tujuan"&overwrite=true&remove_src=false&_sid=SID_KAMU
```

#### 2. Cek Progress (`method=status`)
```http
GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.CopyMove&version=3&method=status&taskid=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.CopyMove&version=3&method=status&taskid=)"TASK_ID_DARI_START"&_sid=SID_KAMU
```

---

### I. Pencarian File (`SYNO.FileStation.Search`)

#### 1. Mulai Pencarian (`method=start`)
```http
GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Search&version=2&method=start&folder_path=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Search&version=2&method=start&folder_path=)["/nama_folder"]&pattern="kata_kunci"&_sid=SID_KAMU
```

#### 2. Ambil Hasil Pencarian (`method=list`)
```http
GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Search&version=2&method=list&taskid=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Search&version=2&method=list&taskid=)"TASK_ID_DARI_START"&additional=["size","time"]&_sid=SID_KAMU
```

---

### J. Membuat Link Sharing Publik (`SYNO.FileStation.Sharing`)

Digunakan untuk membuat URL publik agar file bisa diunduh tanpa perlu login.

- **API:** `SYNO.FileStation.Sharing` | **Version:** `3` | **Method:** `create`
- **URL Request:**
  ```http
  GET [https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Sharing&version=3&method=create&path=](https://nas-sdm.ipb.ac.id:5001/webapi/entry.cgi?api=SYNO.FileStation.Sharing&version=3&method=create&path=)["/nama_folder/dokumen.pdf"]&_sid=SID_KAMU
  ```

---

## 4. Daftar Kode Error Umum (Troubleshooting)

### Error Global Synology (`100` - `119`)
| Kode | Arti Error | Solusi |
| :---: | :--- | :--- |
| `100` | Unknown error | Cek format URL dan encoding parameter. |
| `101` | No parameter of API, method or version | Pastikan `api`, `version`, dan `method` tertulis di URL. |
| `102` | The requested API does not exist | Cek ejaan nama `api` (case-sensitive). |
| `103` | The requested method does not exist | Cek ejaan nama `method`. |
| `104` | The requested version does not support the functionality | Ubah angka `version` (misal dari `3` ke `2`). |
| `105` | The logged in session does not have permission | Akun tidak punya hak akses ke fitur/folder tersebut. |
| `106` | Session timeout | Token `_sid` sudah kadaluarsa, lakukan login ulang. |
| `119` | SID not found | Parameter `_sid` belum dimasukkan atau tidak valid. |

### Error Spesifik File Station (`400` - `418`)
| Kode | Arti Error | Solusi |
| :---: | :--- | :--- |
| `400` | Invalid parameter of file operation | Cek format parameter `path` atau `folder_path` (pastikan pakai tanda kutip/array JSON jika diminta). |
| `401` | Unknown error of file operation | Kesalahan internal pada sistem file. |
| `402` | System is too busy | Server NAS sedang penuh bebannya. |
| `403` | Invalid user does this file operation | Akun tidak diizinkan melakukan aksi ini. |
| `407` | Operation not permitted | Operasi ditolak oleh permission folder Linux/DSM. |
| `408` | No such file or directory | Path folder atau nama file tidak ditemukan (cek huruf besar/kecil). |
| `414` | File already exists | File sudah ada (set parameter `overwrite=true` jika ingin menimpa). |