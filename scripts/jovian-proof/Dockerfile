# Local rehearsal only: unchanged published PHP base/assets/dependencies + exact app delta.
FROM ghcr.io/wolfman2g1/pyrodactyl@sha256:50bf8a2f7787612a11b527dec7f055dd90398079275ade88f2371761e4e2ca68
COPY --chown=nginx:nginx app/Services/Servers/StartupCommandService.php /app/app/Services/Servers/StartupCommandService.php
COPY --chown=nginx:nginx app/Services/Servers/ServerConfigurationStructureService.php /app/app/Services/Servers/ServerConfigurationStructureService.php
COPY --chown=nginx:nginx app/Services/Elytra/ElytraJobService.php /app/app/Services/Elytra/ElytraJobService.php
