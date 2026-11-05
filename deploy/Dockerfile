ARG RUNTIME_BASE=infoj-judge:ubuntu26.04-native-gcc16.2.0-python3.15.2
FROM ${RUNTIME_BASE}
USER root
# Reuse the installed PHP, GCC, Python and sandbox. No toolchain rebuild/download.
RUN rm -rf /checks /results /opt/infoj/judge-checks /opt/infoj/native-build \
    && mkdir -p /opt/infoj/deploy
COPY deploy/apache.conf /opt/infoj/deploy/apache.conf
WORKDIR /opt/uoj
CMD ["apache2ctl", "-D", "FOREGROUND"]
