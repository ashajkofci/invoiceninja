#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")"
root=$(pwd -P)
dry_run=()
if [[ ${1:-} == --dry-run ]]; then
  dry_run=(--dry-run)
  shift
fi
if (($# == 0)); then
  echo "Usage: bash upload_server.sh [--dry-run] path/to/file [path/to/file ...]" >&2
  exit 2
fi

files=()
for file in "$@"; do
  case "/$file/" in
    //*|*/../*|*/./../*) echo "Use repository-relative file paths: $file" >&2; exit 2 ;;
  esac
  if [[ ! -f $file || $(realpath -e -- "$file") != "$root"/* ]]; then
    echo "Not a file inside the repository: $file" >&2
    exit 2
  fi
  files+=("$file")
done

rsync -rtvR "${dry_run[@]}" -e 'ssh -p 2121' -- "${files[@]}" \
  luciolisdkprod@dkprod.ch:/paynett/
