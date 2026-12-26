#!/usr/bin/env python3
"""Prepare the offline suite image and pinned test dependencies. Network access requires --download."""
import argparse
import gzip
import hashlib
import os
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
import urllib.request

import mariadb_server
import native
import php_suite


def prepare(*, native=False):
    """Give host-side renderers and contract checks their own disposable copy."""
    runtime = Path(tempfile.mkdtemp(prefix='php-runtime-'))
    try:
        if php_suite.RUNTIME.is_dir():
            shutil.copytree(php_suite.RUNTIME, runtime, dirs_exist_ok=True, symlinks=True)
        else:
            with php_suite.image_container(php_suite.image_id()) as cid:
                subprocess.run(['docker', 'cp', f'{cid}:{php_suite.RUNTIME}/.', str(runtime)], check=True)
        binary = runtime / 'usr/bin/php8.4'
        extension = runtime / 'usr/lib/php/20240924/curl.so'
        env = dict(os.environ, PHP_INI_SCAN_DIR='', PHPRC='')
        if native:
            gd = subprocess.run([str(binary), '-n', '-d', 'extension='+str(extension.parent/'gd.so'),
                                 '-r', 'exit(extension_loaded("gd") ? 0 : 1);'],
                                env=env, capture_output=True, text=True, timeout=30)
            if gd.returncode:
                raise RuntimeError('Native PHP GD failed to load. The host needs libgd3 (libgd.so.3) '
                                   'and its dependencies.\n'+(gd.stderr+gd.stdout).strip())
        return runtime, binary, extension
    except BaseException:
        shutil.rmtree(runtime)
        raise


# The stock Paymenter image supplies Composer and its PHP platform. Only the staged copy is writable.
COMPOSER_IMAGE = 'ghcr.io/paymenter/paymenter@sha256:5a18dd5a1384fcf63dfe8880ace152a4fcf15fa3df012ac100e18fb223c85a29'
ROOT = Path(__file__).resolve().parents[1]


def paymenter():
    app = ROOT/native.APP
    if app.exists() or app.is_symlink():
        native.verify(app)
        return
    app.parent.mkdir(exist_ok=True)
    with tempfile.TemporaryDirectory(dir=app.parent) as directory:
        staging = Path(directory)
        archive = staging/'.paymenter-source.tar'
        url = 'https://codeload.github.com/Paymenter/Paymenter/tar.gz/'+native.COMMIT
        with urllib.request.urlopen(url, timeout=90) as response, gzip.GzipFile(fileobj=response) as source:
            with archive.open('wb') as output:
                shutil.copyfileobj(source, output)
        if hashlib.sha256(archive.read_bytes()).hexdigest() != native.ARCHIVE_SHA256:
            raise ValueError('Pinned Paymenter release archive mismatch.')
        with tarfile.open(archive) as package:
            package.extractall(staging, filter='data')
        release = staging/('Paymenter-'+native.COMMIT)
        archive.rename(release/archive.name)
        if hashlib.sha256((release/'composer.lock').read_bytes()).hexdigest() != native.LOCK_SHA256:
            raise ValueError('Pinned dependency lockfile mismatch.')
        auth = ['-e', 'COMPOSER_AUTH'] if os.environ.get('GITHUB_ACTIONS') == 'true' else []
        subprocess.run(['docker', 'run', '--rm', '--memory=2g', '--memory-swap=2g', *auth,
                        '--user', f'{os.getuid()}:{os.getgid()}', '-e', 'COMPOSER_HOME=/tmp/composer',
                        '-v', f'{release}:/release', '-w', '/release', '--entrypoint', '/usr/bin/env',
                        COMPOSER_IMAGE, 'composer', 'install', '--no-interaction', '--no-scripts',
                        '--no-plugins', '--prefer-dist', '--no-progress'], check=True)
        native.verify(release)
        release.rename(app)


def partner():
    pair = ROOT/'.cache/ae-pair'
    if pair.exists() or pair.is_symlink() or os.environ.get('DOMAINS_TEST_AE'):
        return native.ae_source(ROOT)
    with tempfile.TemporaryDirectory() as directory:
        git = ['git', '-C', directory]
        env = dict(php_suite.host_environment(), GIT_TERMINAL_PROMPT='0')
        subprocess.run([*git, 'init', '--quiet', '--bare'], env=env, check=True)
        subprocess.run([*git, 'fetch', '--depth=1', '--no-tags', 'https://github.com/autonomiceng/paymenter-stripe.git',
                        native.AE_COMMIT], env=env, check=True)
        return native.ae_source(ROOT, directory)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--download', action='store_true')
    parser.add_argument('--native', action='store_true', help=argparse.SUPPRESS)  # Legacy no-op.
    parser.add_argument('--only', choices=['image', 'native'], help='Prepare just the PHP image or the native fixtures.')
    parser.add_argument('--without-ae', action='store_true', help='Do not fetch the optional AE Stripe fixture.')
    args = parser.parse_args()
    try:
        if args.only != 'native':
            if args.download:
                php_suite.build()
            print(f'PHP 8.4 suite image ready ({php_suite.image_id()}).')
        if args.download and args.only is None:
            subprocess.run(['docker', 'pull', mariadb_server.IMAGE], check=True)
        if args.download and args.only != 'image':
            paymenter()
            print(f'Paymenter {native.COMMIT} with locked vendor verified at {native.APP}.', flush=True)
            if not args.without_ae:
                partner()
                print(f'AE Stripe {native.AE_COMMIT} verified.')
    except (OSError, RuntimeError, ValueError, subprocess.CalledProcessError) as error:
        raise SystemExit(str(error)) from None
