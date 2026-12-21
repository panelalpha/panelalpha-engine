"""The scripts the `account` area runs."""

# AccountFiles

WRITE = r'''set -eu
tmp=$(mktemp -- "$1.panelalpha-XXXXXXXXXX")
trap 'rm -f -- "$tmp"' EXIT
cat > "$tmp"
chmod -- "$2" "$tmp"
mv -fT -- "$tmp" "$1"'''

REAL_DIRECTORY = r'''[ -d "$1" ] && [ ! -L "$1" ]'''


# AccountCommands

READ_REGULAR_FILE = r'''[ -f "$1" ] || { echo "Not a regular file: $1" >&2; exit 1; }; exec cat -- "$1"'''

# unzip exits 1 on a warning it extracted past
EXTRACT_ZIP = (
    r'''cd -P -- "$2" || exit 1; LC_ALL=C.UTF-8 unzip -o "$1"; status=$?; '''
    r'''[ "$status" -eq 1 ] && exit 0; exit "$status"'''
)

# A directory already in the home that the account does not own (a webserver's cache, a root-owned folder) is left out
# with all it holds, at any depth, and named on stderr: the account cannot write into it, and tar would fail the whole
# merge setting its mode. The name is relative to the home.
COPY_THROUGH_TAR = r'''set -o pipefail
cd -P -- "$1" || exit 1
names=()
for name in "${@:3}"; do names+=("./$name"); done
find -P "${names[@]}" -type d -exec bash -c 't=$0/${1#./}; [ -d "$t" ] && [ ! -L "$t" ] && [ ! -O "$t" ] || exit 1; printf "skipped, owned by another user: %s\n" "${1#./}" >&2' "$2" {} \; -prune -o -print0 \
    | tar --null --no-recursion -T - -cf - \
    | tar -C "$2" -xpf - --no-same-owner --no-overwrite-dir'''

# The log arrives as the file the broker opened without following a link, so a link swapped in at its name afterwards
# is never read: `$p` names that open file, not the name.
TAIL_LOG = (
    r'''p=$1; '''
    r'''[ -f "$p" ] && [ "$(stat -L -c %h -- "$p" 2>/dev/null)" = 1 ] && exec tail -n "$2" -- "$p"; '''
    r'''exit 3'''
)

ENSURE_LOG_FILE = (
    r'''f=$1; if [ -L "$f" ]; then rm -f -- "$f" || exit 1; fi; if [ -e "$f" ] && [ ! -f "$f" ]; '''
    r'''then exit 0; fi; if [ -f "$f" ] && [ "$(stat -c %u:%g -- "$f")" != "$2" ]; '''
    r'''then t=$(mktemp -- "$f.XXXXXX") || exit 1; dd if="$f" of="$t" iflag=nofollow status=none 2>/dev/null || { rm -f -- "$t"; '''
    r'''echo "cannot read $f, left it as it is" >&2; exit 1; }; mv -f -- "$t" "$f" || exit 1; fi; '''
    r'''touch -- "$f" && chmod 664 -- "$f"'''
)

ENTER_DIRECTORY = r'''set -euf
cd -P -- "$1"
home=$(pwd -P)
IFS=/
for part in $2; do
    if [ -L "$part" ]; then
        echo "Refusing to use '$1/$2': '$part' is a symlink." >&2
        exit 3
    fi
    [ -d "$part" ] || mkdir -m "$3" -- "$part"
    cd -P -- "./$part"
done
case "$(pwd -P)/" in
    "$home"/*) ;;
    *) echo "Refusing to use '$1/$2': it leads out of the account's home." >&2; exit 3 ;;
esac
chmod "$3" .'''

WRITE_FILE = ENTER_DIRECTORY + r'''
tmp=$(mktemp .panelalpha-XXXXXXXXXX)
trap 'rm -f -- "$tmp"' EXIT
cat > "$tmp"
chmod 0644 -- "$tmp"
mv -fT -- "$tmp" "$4"'''

REMOVE_FILE = r'''set -euf
cd -P -- "$1"
IFS=/
for part in $2; do
    if [ -L "$part" ]; then
        echo "Refusing to use '$1/$2': '$part' is a symlink." >&2
        exit 3
    fi
    [ -d "$part" ] || exit 0
    cd -P -- "./$part"
done
rm -f -- "$3"'''


# AccountFileManager

# An entry with a trailing slash is what its link points to: `cp -a link/` copies the target, so it is resolved whole.
CONFINE_SCRIPT = (
    r'''home=$(realpath -- "$1") || exit 1; shift; for p; '''
    r'''do case "$p" in F:*|E:*/) r=$(realpath -m -- "${p#?:}") ;; *) q=${p#E:}; '''
    r'''r=$(realpath -m -- "$(dirname -- "$q")")/$(basename -- "$q") ;; esac; '''
    r'''case "$r" in "$home"|"$home"/*) ;; '''
    r'''*) echo "Refusing ${p#?:}: it resolves outside the project home" >&2; exit 3 ;; esac; done'''
)

ENTRY_TYPE_SCRIPT = (
    r'''if [ ! -e "$1" ]; then if [ -L "$1" ]; then echo dangling; else echo missing; fi; '''
    r'''elif [ -d "$1" ]; then if [ -L "$2" ]; then echo dir-link; else echo dir; fi; else echo file; fi'''
)

RESOLVED_FILE_SCRIPT = r'''[ -f "$1" ] && realpath -e -- "$1"'''

ENTRY_FIELDS = r'''%f\0%y\0%s\0%T@\0%m\0%U\0%G\0%l\0%Y\0'''

# Nothing is written to a file: an account at its disk quota could not write one, and its listing would come back
# empty exactly when it needs to find what to delete. The count and the page are two reads of the directory.
LIST_PAGE_SCRIPT = (
    r'''cd -- "$1" && [ -r . ] || exit 1; limit=$2; shift 2; '''
    r'''total=$(find . -mindepth 1 -maxdepth 1 "$@" -printf x | wc -c) || exit 1; [ "$total" -gt 0 ] || exit 0; '''
    r'''printf '%s\0' "$total"; '''
    r'''find . -mindepth 1 -maxdepth 1 "$@" \( -type d -printf '0%p\0' -o -printf '1%p\0' \) | LC_ALL=C sort -z '''
    r'''| head -z -n "$limit" | sed -z 's/^.//' '''
    r"""| find -files0-from - -maxdepth 0 -printf '%f\0%y\0%s\0%T@\0%m\0%U\0%G\0%l\0%Y\0'"""
)

# a folder the account cannot write to, the destination or the one it would be made in, is printed with exit 6. An
# unpacked folder the archive left without the owner's rwx gets them first: a folder is moved to a new parent only by
# an owner who may write it, and one nobody may open could not be managed in the home either
MOVE_UNPACKED_SCRIPT = (
    r'''src=$1; home=$(realpath -- "$2") || exit 1; p=${3%/}; d=$p; while [ ! -e "$d" ]; do d=$(dirname -- "$d"); done; '''
    r'''[ "$d" = "$p" ] || { [ -d "$d" ] && [ -w "$d" ]; } || { printf %s "$d"; exit 6; }; '''
    r'''mkdir -p -- "$3" && cd -- "$3" || exit 1; '''
    r'''case $(pwd -P) in "$home"|"$home"/*) ;; '''
    r'''*) echo "Refusing $3: it resolves outside the project home" >&2; exit 3 ;; esac; '''
    r'''[ -w . ] || { printf %s "$p"; exit 6; }; '''
    r'''find "$src" -mindepth 1 -type d ! -perm -u=rwx -exec chmod u+rwx -- {} \; 2>/dev/null; '''
    r'''set --; for e in "$src"/* "$src"/.[!.]* "$src"/..?*; '''
    r'''do if [ -e "$e" ] || [ -L "$e" ]; then set -- "$@" "${e##*/}"; fi; done; taken=0; for n; '''
    r'''do if [ -e "./$n" ] || [ -L "./$n" ]; then printf '%s\0' "$n"; taken=1; fi; done; '''
    r'''[ "$taken" = 0 ] || exit 4; for n; '''
    r'''do mv --update=none-fail -T -- "$src/$n" "./$n" || { printf '%s\0' "$n"; exit 5; }; done'''
)

# Walks from the home into a folder below it one name at a time, links followed, and refuses with exit 3 as soon as a
# step resolves outside the home. The check and the command that follows are one call: a folder swapped for a link
# after an earlier check cannot take the command out of the home. `enter <home> <folder> 1` makes a missing folder,
# printing the folder it could not be made in with exit 6; a folder it cannot enter returns 1. `$at` is the folder
# entered, as given.
ENTER_FOLDER = r'''inside() { case $(pwd -P) in "$real"|"$real"/*) ;; *) echo "Refusing $1: it resolves outside the project home" >&2; exit 3 ;; esac; }
enter() {
    h=${1%/}; real=$(realpath -- "$h") || exit 1
    case $2/ in "$h"/*) ;; *) echo "Refusing $2: it resolves outside the project home" >&2; exit 3 ;; esac
    cd -P -- "$h" || exit 1; at=$h; rest=${2#"$h"}; ifs=$IFS
    set -f; IFS=/
    for part in $rest; do
        [ -n "$part" ] || continue
        if [ "$3" = 1 ] && [ ! -e "$part" ] && [ ! -L "$part" ]; then
            mkdir -- "$part" 2>/dev/null || { printf %s "$at"; exit 6; }
        fi
        cd -P -- "./$part" 2>/dev/null || { IFS=$ifs; set +f; return 1; }
        inside "$2"
        at=$at/$part
    done
    IFS=$ifs; set +f
}
'''

# Written to a temporary file beside the target and renamed over it, so a write that fails part way (the disk quota,
# a full disk) leaves the old file as it was and gives back the space it took. The target's folder is entered from the
# home ($3), made as needed, and the target's own link followed, each step checked to stay in the home; the write is
# then made in the folder entered, by name. A file the account may write in a folder it may not is still written in
# place: no rename is possible. A file that was there keeps its mode (a 0600 secret stays private, a script keeps its
# exec bit); a new one is 0644. A target that is a folder exits 7 before anything is written.
WRITE_AS_USER_SCRIPT = ENTER_FOLDER + r'''src=$1; target=$2
enter "$3" "$(dirname -- "$target")" 1 || exit 6
n=$(basename -- "$target")
if [ -L "$n" ]; then
    t=$(realpath -m -- "$n") || exit 1; cd -P -- "$(dirname -- "$t")" 2>/dev/null || exit 6; inside "$target"; n=$(basename -- "$t")
fi
[ -d "$n" ] && exit 7
if [ -w . ]; then
    tmp=$(mktemp -- .panelalpha-XXXXXXXXXX) || exit 1; trap 'rm -f -- "$tmp"' EXIT
    cat -- "$src" > "$tmp" && if [ -f "$n" ]; then chmod --reference="$n" -- "$tmp"; else chmod 644 -- "$tmp"; fi && mv -fT -- "$tmp" "$n"
elif [ -w "$n" ]; then cat -- "$src" > "$n"; else exit 6; fi'''

# The folders above the new one are entered from the home ($3), and made with $2 = 1, each checked to stay in the home;
# the folder the new one cannot be made in is printed with exit 6.
MKDIR_SCRIPT = ENTER_FOLDER + r'''p=${1%/}
enter "$3" "$(dirname -- "$p")" "$2" || { echo "mkdir: cannot create directory '$1': No such file or directory" >&2; exit 1; }
n=$(basename -- "$p")
if [ -e "$n" ] || [ -L "$n" ]; then { [ "$2" = 1 ] && [ -d "$n" ]; } && exit 0; exec mkdir -- "$n"; fi
[ -w . ] || { printf %s "$at"; exit 6; }
exec mkdir -- "$n"'''

# The command after the home ($1) and a folder ($2) runs in that folder, entered from the home and checked to stay in
# it, so the names it is given there are the folder's, whatever a link swapped in since says.
IN_FOLDER_SCRIPT = ENTER_FOLDER + r'''f=$2; enter "$1" "$f" 0 || { echo "No such folder: $f" >&2; exit 1; }; shift 2; exec "$@"'''

# A command run on an entry of a folder held open as descriptor 9: its messages name the folder as it was given ($1),
# never the descriptor.
PINNED_SOURCE = r'''pinned=/proc/self/fd/9
said() { err=$("${@:2}" 2>&1 >&3); status=$?; [ -z "$err" ] || printf '%s\n' "${err//"$pinned"/"$1"}" >&2; return "$status"; } 3>&1
'''

# `mv` or `cp -a` ($3) of $1 to $2, both folders entered from the home ($4), the source's held open: into the folder
# $2 names when it is one, entered and checked too, otherwise onto the name itself, so a link swapped in for it is
# replaced, never followed. A copy that fails part-way (a path over PATH_MAX, a full quota) is removed again when its
# name was new.
MOVE_OR_COPY_SCRIPT = ENTER_FOLDER + PINNED_SOURCE + r'''src=${1%/}; dest=${2%/}; op=$3; from=$(dirname -- "$src"); name=$(basename -- "$src")
enter "$4" "$from" 0 || { echo "No such folder: $from" >&2; exit 1; }
exec 9<.
enter "$4" "$(dirname -- "$dest")" 0 || { echo "No such folder: $(dirname -- "$dest")" >&2; exit 1; }
n=./$(basename -- "$dest"); t=-T
if [ -d "$n" ]; then cd -P -- "$n" || exit 1; inside "$2"; n=.; t=; fi
if [ "$op" = mv ]; then said "$from" mv $t -- "$pinned/$name" "$n"; exit; fi
made=$n; [ -n "$t" ] || made=./$name
fresh=1; if [ -e "$made" ] || [ -L "$made" ]; then fresh=0; fi
said "$from" cp -a --remove-destination $t -- "$pinned/$name" "$n" && exit 0
status=$?; [ "$fresh" = 0 ] || rm -rf -- "$made"; exit "$status"'''

# The entries of the folder $3 moved into the folder $2, both entered from the home ($1) and $3 held open, with --force
# ($4 = 1) or --no-clobber. A name new to the folder adds an entry to it, which is where a full quota stops mv part-way:
# those names are moved first and, when one fails, every one of them is moved back, so the quota leaves both folders as
# they were.
MOVE_ENTRIES_SCRIPT = ENTER_FOLDER + PINNED_SOURCE + r'''f=$2; src=${3%/}; force=$4; new=(); old=()
enter "$1" "$src" 0 || { echo "No such folder: $src" >&2; exit 1; }
exec 9<.
enter "$1" "$f" 0 || { echo "No such folder: $f" >&2; exit 1; }
while IFS= read -r -d '' e; do
    n=./${e##*/}
    if [ -e "$n" ] || [ -L "$n" ]; then old+=("$e"); else new+=("$e"); fi
done < <(find "$pinned/" -mindepth 1 -maxdepth 1 -print0)
if [ ${#new[@]} -gt 0 ] && ! err=$(printf '%s\0' "${new[@]}" | xargs -0 mv -t . -- 2>&1); then
    for e in "${new[@]}"; do
        n=./${e##*/}
        if { [ -e "$n" ] || [ -L "$n" ]; } && [ ! -e "$e" ] && [ ! -L "$e" ]; then mv -T -- "$n" "$e"; fi
    done
    case $err in *'Disk quota exceeded'*) echo "mv: Disk quota exceeded; nothing was moved" >&2 ;; *) printf '%s\n' "${err//"$pinned"/"$src"}" >&2 ;; esac
    exit 1
fi
[ "$force" = 1 ] && [ ${#old[@]} -gt 0 ] || exit 0
moveOver() { printf '%s\0' "${old[@]}" | xargs -0 mv --force -t . --; }
said "$src" moveOver'''

# the folder the archive goes into, when it is not one the account can write to, is printed with exit 6 before zip runs:
# zip itself fails there with a bare I/O error. zip keeps a descriptor open for every folder level it is in and leaves
# out, silently and with exit 0, what lies below the level where it runs out, so it gets every descriptor it may have.
ZIP_INTO_SCRIPT = r'''d=$(dirname -- "$1"); shift; [ -d "$d" ] && [ -w "$d" ] || { printf %s "$d"; exit 6; }
n=$(ulimit -Hn); case $n in ''|*[!0-9]*) n=1048576 ;; esac; ulimit -n "$n" 2>/dev/null
exec "$@"'''

# account.zipFrom's: the folder the archive goes into ($2's) is entered from the home ($6) and held open, then the
# folder zip runs in ($1), so a link swapped in for either is never followed. The folder the archive cannot be written
# into is printed with exit 6, as ZIP_INTO_SCRIPT does, and zip gets every descriptor it may have.
ZIP_FROM_SCRIPT = ENTER_FOLDER + r'''work=$1; zip=$2; name=$3; level=$4; date=$5; d=$(dirname -- "$zip")
enter "$6" "$d" 0 && [ -w . ] || { printf %s "$d"; exit 6; }
exec 8<.
enter "$6" "$work" 0 || { echo "No such folder: $work" >&2; exit 1; }
n=$(ulimit -Hn); case $n in ''|*[!0-9]*) n=1048576 ;; esac; ulimit -n "$n" 2>/dev/null
set -- -y "-r$level"; [ -z "$date" ] || set -- "$@" --from-date "$date"
pinned=/proc/self/fd/8
{ err=$(zip "$@" "$pinned/$(basename -- "$zip")" "$name" 2>&1 >&3); status=$?; } 3>&1
[ -z "$err" ] || printf '%s\n' "${err//"$pinned"/"$d"}" >&2
exit "$status"'''

# the folder the entry is unlinked from, when the account cannot write to it, is printed with exit 6 before rm runs;
# with $2 = 1 so is the first folder of the tree it cannot list or empty, since `rm -r` removes everything it can and
# fails only then, leaving part of the tree
REMOVE_ENTRY_SCRIPT = r'''p=${1%/}; d=$(dirname -- "$p"); r=$2; shift 2; [ -w "$d" ] || { printf %s "$d"; exit 6; }
if [ "$r" = 1 ] && [ -d "$p" ] && [ ! -L "$p" ]; then
    f=$(find "$p" -type d -exec sh -c 'for d; do [ -r "$d" ] && [ -w "$d" ] && [ -x "$d" ] || printf "%s\n" "$d"; done' sh {} + 2>/dev/null | head -n 1)
    [ -z "$f" ] || { printf %s "$f"; exit 6; }
fi
exec rm "$@"'''

# The archive ($1) is opened in its folder, entered from the home ($3), and what was opened must still be a regular
# file in the home: a link swapped in for the folder or the file is refused.
STAGE_COPY_SCRIPT = ENTER_FOLDER + r'''n=./$(basename -- "$1")
enter "$3" "$(dirname -- "$1")" 0 && [ -f "$n" ] || { echo "Not a regular file: $1" >&2; exit 1; }
exec 9<"$n"
[ -f /proc/self/fd/9 ] || { echo "Not a regular file: $1" >&2; exit 1; }
case $(realpath -- /proc/self/fd/9) in "$real"/*) ;; *) echo "Refusing $1: it resolves outside the project home" >&2; exit 3 ;; esac
cat <&9 > "$2"'''

GUNZIP_SCRIPT = r'''gzip -dc -- "$1" > "$2"'''
