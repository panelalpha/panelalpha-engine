<?php

namespace App\Lib\Deploy\Platform\Runtime;

/**
 * A Gradle `jar` with a Main-Class but none of its dependencies, run from the build's runtime classpath. `assemble`
 * builds that thin jar and only the tasks a project wires to it: FitNesse puts its dependencies in a `standaloneJar`
 * that `assemble` does not run, and `java -jar` on the thin one ends in NoClassDefFoundError.
 *
 * An init script, so the project's own scripts stay as they are. After `assemble` it looks at the root project's `jar`
 * and, when that is thin, copies the runtime classpath beside it and names the jar, its Main-Class and the classpath in
 * {@see DIR}. A jar that carries its dependencies (a Boot jar, a jar holding a dependency's classes) or names its own
 * `Class-Path` gets nothing, and the start runs it with `java -jar` as before. The script never fails the build.
 */
final class GradleRuntimeClasspath
{
    /** From the project root, where the start reads it. */
    public const DIR = 'build/panelalpha-runtime';

    public const INIT_SCRIPT = '/tmp/panelalpha-runtime-classpath.gradle';

    /** Groovy only in double quotes and with no `$`: each line goes to the shell in single quotes. */
    private const SCRIPT = <<<'GROOVY'
        rootProject {
            plugins.withId("java") {
                def root = rootDir
                def jarFile = tasks.named("jar").flatMap { it.archiveFile }
                def deps = files(configurations.runtimeClasspath)
                def runtime = tasks.register("panelalphaRuntimeClasspath") {
                    doLast {
                        def out = new File(root, "build/panelalpha-runtime")
                        out.deleteDir()
                        try {
                            def jar = jarFile.get().asFile
                            def libs = deps.files.findAll { it.isFile() && it.name.endsWith(".jar") }
                            if (!jar.isFile() || libs.isEmpty()) {
                                return
                            }
                            def classIn = { File file ->
                                def zip = new java.util.jar.JarFile(file)
                                try {
                                    def entry = Collections.list(zip.entries()).find { e -> !e.directory && e.name.endsWith(".class") && !e.name.startsWith("META-INF/") && e.name != "module-info.class" }
                                    return entry?.name
                                } finally {
                                    zip.close()
                                }
                            }
                            def app = new java.util.jar.JarFile(jar)
                            try {
                                def attributes = app.manifest?.mainAttributes
                                def main = attributes?.getValue("Main-Class")
                                if (main == null || attributes.getValue("Class-Path") != null || app.getEntry("BOOT-INF/") != null) {
                                    return
                                }
                                if (libs.any { lib -> def name = classIn(lib); name != null && app.getEntry(name) != null }) {
                                    return
                                }
                                def dir = new File(out, "lib")
                                dir.mkdirs()
                                def classpath = []
                                libs.eachWithIndex { lib, i ->
                                    def name = String.format("%03d-%s", i, lib.name)
                                    java.nio.file.Files.copy(lib.toPath(), new File(dir, name).toPath())
                                    classpath << "build/panelalpha-runtime/lib/" + name
                                }
                                new File(out, "classpath").text = classpath.join(":")
                                new File(out, "main").text = main
                                new File(out, "jar").text = root.toPath().relativize(jar.toPath()).toString()
                            } finally {
                                app.close()
                            }
                        } catch (Exception e) {
                            out.deleteDir()
                            System.out.println("PANELALPHA: the jar keeps java -jar, its runtime classpath was not copied: " + e.message)
                        }
                    }
                }
                tasks.named("assemble") { finalizedBy runtime }
            }
        }
        GROOVY;

    public static function script(): string
    {
        return self::SCRIPT."\n";
    }

    /** Writes {@see INIT_SCRIPT} in the build container; `gradle --init-script` then reads it. */
    public static function writeCommand(): string
    {
        $lines = array_map(escapeshellarg(...), explode("\n", self::SCRIPT));

        return "printf '%s\\n' ".implode(' ', $lines).' > '.self::INIT_SCRIPT;
    }

    /**
     * Start-command fragment: the chosen `$jar`, when it is the thin jar the build named, runs on that classpath.
     */
    public static function startFragment(): string
    {
        $dir = self::DIR;

        return " rt={$dir}; if [ -s \"\$rt/jar\" ] && [ \"\$jar\" = \"\$(cat \"\$rt/jar\")\" ]; then"
            .' exec java -cp "$jar:$(cat "$rt/classpath")" "$(cat "$rt/main")"; fi;';
    }
}
