"""Static package isolation and scheduler checks; does not need YunoHost."""
import pathlib
import subprocess
import tomllib

root = pathlib.Path(__file__).resolve().parents[1]
manifest = tomllib.loads((root / "manifest.toml").read_text())
assert manifest["id"] == "easyappointments-lab"
assert manifest["integration"]["multi_instance"] is False
assert manifest["install"]["init_main_permission"]["default"] == "admins"
assert manifest["resources"]["database"]["type"] == "mysql"
assert "php8.5" in manifest["resources"]["apt"]["packages"]
assert "ynh-lab-1.6.1-caldav.1-6f85f2b" in manifest["resources"]["sources"]["main"]["url"]
assert len(manifest["resources"]["sources"]["main"]["sha256"]) == 64
config = (root / "conf/config.php").read_text()
assert "__DB_NAME__" in config and "__DB_USER__" in config and "__DB_PWD__" in config
assert "'mail.invalid'" in (root / "conf/email.php").read_text()
common = root / "scripts/_common.sh"
for p in (root / "scripts").iterdir():
    subprocess.run(["bash", "-n", str(p)], check=True)
    if p != common:
        assert "lab_guard" in p.read_text(), p
for env, success in [
    ({"app":"easyappointments", "install_dir":"/var/www/easyappointments", "domain":"rdv.owavi.com"}, False),
    ({"app":"easyappointments-lab", "install_dir":"/var/www/easyappointments", "domain":"lab.invalid"}, False),
    ({"app":"easyappointments-lab", "install_dir":"/var/www/easyappointments-lab", "domain":"rdv.owavi.com"}, False),
    ({"app":"easyappointments-lab", "install_dir":"/var/www/easyappointments-lab", "domain":"lab.invalid"}, True),
]:
    p = subprocess.run(["bash", "-c", 'source "$1"; lab_guard', "test", str(common)], env=env)
    assert (p.returncode == 0) == success
for database, success in [("easyappointments", False), ("easyappointments_lab", True)]:
    p = subprocess.run(["bash", "-c", 'source "$1"; lab_database_guard', "test", str(common)],
                       env={"db_name": database, "db_user": database})
    assert (p.returncode == 0) == success
install = (root / "scripts/install").read_text()
assert "lab_install_workers" in install and "enable --now" not in install
assert "console install" not in install
assert "console migrate fresh" not in (root / "scripts/upgrade").read_text()
for worker, seconds in [("sync", 60), ("notifications", 15)]:
    service = (root / f"conf/{worker}.service").read_text()
    timer = (root / f"conf/{worker}.timer").read_text()
    assert "User=__APP__" in service
    assert "ConditionPathExists=/etc/yunohost/apps/__APP__/workers-approved" in service
    assert f"OnUnitInactiveSec={seconds}s" in timer
print("PACKAGE_ISOLATION_OK: separate identity, database guard, production domain guard, disabled workers, syntax and manifest")
