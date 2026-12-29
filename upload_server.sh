#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")"
root=$(pwd -P)
destination=luciolisdkprod@dkprod.ch:/paynett/

if [[ ${1:-} == --all ]]; then
  shift
  apply=0
  case "${1:-}" in
    '') options=(--dry-run); echo 'Preview only. Add --apply to upload.' ;;
    --apply)
      unmerged=$(git ls-files -u)
      if [[ -n $unmerged ]]; then
        echo 'Resolve Git conflicts before uploading the full repository.' >&2
        exit 2
      fi
      for operation in MERGE_HEAD CHERRY_PICK_HEAD REVERT_HEAD rebase-merge rebase-apply; do
        operation_path=$(git rev-parse --git-path "$operation")
        if [[ -e $operation_path ]]; then
          echo 'Finish the Git operation before uploading the full repository.' >&2
          exit 2
        fi
      done
      options=()
      apply=1
      shift
      ;;
    *) echo 'Usage: bash upload_server.sh --all [--apply]' >&2; exit 2 ;;
  esac
  if (($# != 0)); then
    echo 'Usage: bash upload_server.sh --all [--apply]' >&2
    exit 2
  fi
  rsync -rtvc --omit-dir-times --itemize-changes --stats ${options[@]+"${options[@]}"} \
    --exclude-from="$root/upload_server.exclude" -e 'ssh -p 2121' -- ./ "$destination"
  if ((apply)); then
    echo 'Upload complete. Installing production dependencies on the server...'
    if ! ssh -p 2121 luciolisdkprod@dkprod.ch \
      'cd /paynett && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader'; then
      echo 'Upload completed, but Composer failed on the server.' >&2
      exit 1
    fi
  fi
  exit
fi

dry_run=()
if [[ ${1:-} == --dry-run ]]; then
  dry_run=(--dry-run)
  shift
fi
if (($# == 0)); then
  echo "Usage: bash upload_server.sh [--dry-run] path/to/file [...] | --all [--apply]" >&2
  exit 2
fi

files=()
for file in "$@"; do
  case "/$file/" in
    //*|*/../*|*/./../*) echo "Use repository-relative file paths: $file" >&2; exit 2 ;;
  esac
  if [[ ! -f $file || $(realpath -- "$file") != "$root"/* ]]; then
    echo "Not a file inside the repository: $file" >&2
    exit 2
  fi
  files+=("$file")
done

rsync -rtvR ${dry_run[@]+"${dry_run[@]}"} -e 'ssh -p 2121' -- "${files[@]}" \
  "$destination"
