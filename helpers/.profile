####
# .profile for use on Synology
####

# Only set a fallback HOME if somehow unset and running as root
if [ -z "${HOME:-}" ] && [ "$(id -u)" -eq 0 ]; then
        HOME=/root
        export HOME
fi

# Only run interactive terminal tweaks on a real TTY in an interactive Bash shell
if [ -n "${BASH_VERSION:-}" ] && [ -n "${PS1:-}" ] && [ -t 0 ] && [ -t 1 ]; then
        shopt -s checkwinsize

        refresh_winsize() {
                local lines columns
                # Query cursor position (CPR) to detect terminal dimensions when stty/TIOCGWINSZ lags
                printf '\0337\033[r\033[999;999H\033[6n'
                IFS='[;R' read -r -d 'R' _ lines columns _ < /dev/tty 2>/dev/null || true
                printf '\0338'

                if [[ "$columns" =~ ^[0-9]+$ ]] && [[ "$lines" =~ ^[0-9]+$ ]] && [ "$columns" -gt 1 ]; then
                        columns=$((columns - 1))
                        export COLUMNS="$columns"
                        export LINES="$lines"
                        stty cols "$columns" rows "$lines" 2>/dev/null || true
                fi
        }

        alias resize='refresh_winsize'
        refresh_winsize

        vim() {
                refresh_winsize
                TERM=xterm command vi "$@"
        }
        alias vi='vim'

        alias ps='COLUMNS=1024 ps'
fi

case "${TERM:-}" in
        screen-256color)
                alias htop='TERM=screen htop'
                ;;
        xterm-256color)
                alias htop='TERM=xterm htop'
                ;;
esac

if ls --color=auto /dev/null >/dev/null 2>&1; then
        alias ls='ls -lhF --color=auto'
else
        alias ls='ls -lhF'
fi

# Source user-specific size check first, or /root's version if running as root
if [ -n "${HOME:-}" ] && [ -f "${HOME}/.profile.size_check" ]; then
        . "${HOME}/.profile.size_check"
elif [ "$(id -u)" -eq 0 ] && [ -f "/root/.profile.size_check" ]; then
        . "/root/.profile.size_check"
fi