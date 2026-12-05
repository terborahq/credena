# shellcheck shell=bash

native_php_extension_loaded() {
  "$1" -m | grep -Fxi -- "$2" >/dev/null
}

ensure_native_php_extensions() {
  local version=$1 cli=$2 fpm=$3 config=$4 extension sapi binary
  local -a packages=()
  for extension in ctype mbstring; do
    if native_php_extension_loaded "$cli" "$extension" && native_php_extension_loaded "$fpm" "$extension"; then
      continue
    fi
    if [[ ! -r $config/$version/mods-available/$extension.ini ]]; then
      if [[ $extension == ctype ]]; then
        packages+=("php$version-common")
      else
        packages+=("php$version-mbstring")
      fi
    fi
  done
  if ((${#packages[@]})); then
    DEBIAN_FRONTEND=noninteractive apt-get install -y "${packages[@]}" || fail "Could not install the needed PHP $version modules."
  fi

  for sapi in cli fpm; do
    binary=$cli
    if [[ $sapi == fpm ]]; then binary=$fpm; fi
    for extension in ctype mbstring; do
      if ! native_php_extension_loaded "$binary" "$extension"; then
        phpenmod -v "$version" -s "$sapi" "$extension" && native_php_extension_loaded "$binary" "$extension" ||
          fail "Enable the native $extension extension for PHP $version $sapi."
      fi
    done
  done
}
