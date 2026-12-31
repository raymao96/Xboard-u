"""Build portable example ZIPs with Python 3, without changing the source tree."""
import hashlib
import json
from pathlib import Path
import sys
from zipfile import ZipFile, ZipInfo


def updated(path, source):
    if path == "config.json":
        config = json.loads(source)
        config["version"] = "1.0.1"
        config["admin_crud"]["categories"]["api"]["delete"] = "/plugin/notice-category/categories/delete"
        return json.dumps(config, ensure_ascii=False, indent=2) + "\n"
    if path == "routes/api.php":
        route = "    Route::post('notice_category/categories/delete', 'CategoryController@delete');"
        if source.count(route) != 1:
            raise ValueError("Missing base delete route")
        return source.replace(route, route + "\n" + route.replace("notice_category", "notice-category"))
    if path == "Controllers/CategoryController.php":
        response = "return response()->json(['status' => 'success', 'data' => null]);"
        if source.count(response) != 2:
            raise ValueError("Missing base edit or delete response")
        return source.replace(response, "return $this->success($this->formatRow($record));", 1)
    return source


def package(output, name, upgrade=False):
    root = Path(__file__).parent / name
    config = json.loads((root / "config.json").read_text(encoding="utf-8"))
    version = "1.0.1" if upgrade else config["version"]
    archive = output / f"{config['code']}-{version}.zip"
    with ZipFile(archive, "w") as bundle:
        for file in sorted(root.rglob("*"), key=lambda p: p.relative_to(root).as_posix()):
            if file.is_file() and file.suffix in {".php", ".json", ".md"}:
                path = file.relative_to(root).as_posix()
                source = file.read_text(encoding="utf-8")
                entry = ZipInfo(name + "/" + path, (2026, 12, 26, 0, 0, 0))
                entry.create_system = 3
                entry.external_attr = 0o100644 << 16
                bundle.writestr(entry, updated(path, source) if upgrade else source)
    return hashlib.sha256(archive.read_bytes()).hexdigest() + "  " + archive.name


if __name__ == "__main__":
    if len(sys.argv) != 2:
        raise SystemExit("Usage: python3 build.py OUTPUT_DIRECTORY")
    output = Path(sys.argv[1])
    output.mkdir(parents=True, exist_ok=True)
    hashes = [package(output, "TicketMarker"), package(output, "NoticeCategory"),
              package(output, "NoticeCategory", upgrade=True), package(output, "TrafficTrend")]
    (output / "SHA256SUMS").write_bytes(("\n".join(hashes) + "\n").encode("utf-8"))
    print(*hashes, sep="\n")
