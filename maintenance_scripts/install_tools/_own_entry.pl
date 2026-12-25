#!/usr/bin/env perl
# _own_entry.pl - Set the mode and the owner of files and folders named on
# standard input, following no link anywhere on the way to one.
#
# VERSION: 1.0
#
# Usage: find ROOT... -printf '%H\0%P\0' | perl _own_entry.pl MODE USER:GROUP
#
# The folders fix_permissions.sh walks belong to the web user, who can put a
# link where a file or a folder was after find listed it and before root
# changes it. chmod and chown by path would then change whatever the link
# names, anywhere on the machine. Here each entry is reached from its root one
# folder at a time, each opened inside the one before it and never through a
# link, and what is changed is the thing that was opened, not its name.
#
# Read: pairs of a root (an absolute path) and a path below it, each ended by
# a NUL; an empty path is the root itself. MODE is octal. An entry that is
# neither a file nor a folder, that is gone, or that has a link in its path by
# now is passed over: it is not what the walk found. The mode is set before
# the owner, so no entry is ever its new owner's at a mode they cannot use; a
# folder keeps its setuid and setgid bits, as chmod keeps them. What is right
# already is left alone (a change nobody needed is a change a backup copies).
#
# Exits 1 when a change was refused, each named on standard error; else 0. An
# entry its owner holds a lease on (fcntl F_SETLEASE, which needs no rights)
# cannot be opened just then: it is named and passed over where it belongs to
# USER already, or whoever owns a file could make every run fail.
# perl, because it is part of the base system of every machine here and can
# open a name inside an open folder; no shell tool can.

use strict;
use warnings;
use Errno qw(ENOENT ENOTDIR ELOOP ENXIO EAGAIN);
use Fcntl qw(:DEFAULT :mode);

my ($mode, $owner) = @ARGV;
defined $owner && $mode =~ /^[0-7]{3,4}$/ && $owner =~ /^([^:]+):([^:]+)$/
    or die "usage: _own_entry.pl MODE USER:GROUP < pairs of ROOT and PATH, NUL-ended\n";
my ($user, $group) = ($1, $2);
my $uid = $user =~ /^\d+$/ ? $user : getpwnam($user);
my $gid = $group =~ /^\d+$/ ? $group : getgrnam($group);
defined $uid && defined $gid or die "_own_entry.pl: no such user or group: $owner\n";
$mode = oct $mode;

my $failed = 0;
sub refused {
    my ($what, $root, $path) = @_;
    # Not there any more, or not reached without a link: not the entry found.
    return if $what eq 'open' && ($!{ENOENT} || $!{ENOTDIR} || $!{ELOOP} || $!{ENXIO});
    my $why = "$!";
    my $name = $path eq '' ? $root : "$root/$path";
    $name =~ s/[^\x20-\x7e]/?/g;
    print STDERR "_own_entry.pl: cannot $what '$name': $why\n";
    $failed = 1;
}

# The folders open now, from the root down: [name, handle]. Entries come in
# the order of a walk, so the next one shares most of them.
my @open;
sub enter {
    my ($name) = @_;
    return if @open && !chdir $open[-1][1];
    sysopen my $folder, $name, O_RDONLY | O_DIRECTORY | O_NOFOLLOW | O_NONBLOCK or return;
    push @open, [$name, $folder];
    return 1;
}

$/ = "\0";
binmode STDIN;
ENTRY: while (defined(my $root = <STDIN>)) {
    my $path = <STDIN>;
    defined $path or die "_own_entry.pl: a root with no path after it\n";
    chomp($root, $path);
    $root =~ m{^/} or die "_own_entry.pl: a root is an absolute path\n";
    my @parts = split m{/}, $path, -1;
    if (grep { $_ eq '' || $_ eq '.' || $_ eq '..' } @parts) {
        die "_own_entry.pl: a path with an empty part, . or .. in it\n";
    }
    my $entry = $root;
    if (@parts) {
        $entry = pop @parts;
        my @way = ($root, @parts);
        my $same = 0;
        $same++ while $same < @open && $same < @way && $open[$same][0] eq $way[$same];
        $#open = $same - 1;
        for my $part (@way[$same .. $#way]) {
            enter($part) or do { refused('open', $root, $path); next ENTRY };
        }
        chdir $open[-1][1] or do { refused('open', $root, $path); next ENTRY };
    }
    sysopen my $handle, $entry, O_RDONLY | O_NOFOLLOW | O_NONBLOCK | O_NOCTTY or do {
        # Held by a lease. One that is to be taken from its owner is a change
        # that was refused.
        my ($why, @is) = ($!, lstat $entry);
        $! = $why;
        my $theirs = $!{EAGAIN} && @is && $is[4] == $uid;
        my $before = $failed;
        refused('open', $root, $path);
        $failed = $before if $theirs;
        next ENTRY;
    };
    my @is = stat $handle or do { refused('read', $root, $path); next ENTRY };
    next ENTRY unless S_ISREG($is[2]) || S_ISDIR($is[2]);
    my $want = S_ISDIR($is[2]) ? $mode | ($is[2] & 06000) : $mode;
    if (($is[2] & 07777) != $want) {
        chmod $want, $handle or refused('change the mode of', $root, $path);
    }
    if ($is[4] != $uid || $is[5] != $gid) {
        chown $uid, $gid, $handle or refused('change the owner of', $root, $path);
    }
}
exit $failed;
